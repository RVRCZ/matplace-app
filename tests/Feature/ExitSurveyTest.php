<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\ExitAnswer;
use App\Models\FarmOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Why are you leaving?" (Roman, 29 Nov 2026): the window on the pages, POST /api/exit, the answers in the admin. */
class ExitSurveyTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);

        return $admin;
    }

    public function test_a_tool_page_carries_the_question_and_the_switch_takes_it_away(): void
    {
        $this->get(route((string) config('tools.figure.route')))->assertOk()
            ->assertSee('id="exit-survey"', false)->assertSee('data-page="figure"', false)
            ->assertSee('Než odejdete: co vám tu nesedí?')
            ->assertSee('data-exit-reason="look"', false)->assertSee('data-exit-reason="slow"', false)
            ->assertDontSee('data-exit-reason="delivery"', false);

        config(['features.exit_survey' => false]);
        $this->get(route((string) config('tools.figure.route')))->assertOk()->assertDontSee('id="exit-survey"', false);
    }

    public function test_an_unpaid_order_asks_its_customer_in_the_bar_under_the_price_and_a_paid_one_does_not(): void
    {
        // since 8 Dec 2026 the order page asks "Proč zatím neobjednáváte?" in a bar under the price (partials/order_question,
        // PriceClarityTest), never in this window, whatever the window's switch says
        $order = FarmOrder::factory()->create(['status' => FarmOrder::STATUS_SLICED]);
        $this->actingAs($order->user)->get(route('farm.orders.show', $order))->assertOk()
            ->assertDontSee('id="exit-survey"', false)->assertDontSee('data-exit-reason=', false)
            ->assertSee('id="order-question"', false)->assertSee('data-order="'.$order->token.'"', false)
            ->assertSee('data-oq-reason="delivery"', false);

        $paid = FarmOrder::factory()->create(['status' => FarmOrder::STATUS_QUEUED, 'user_id' => $order->user_id]);
        $this->actingAs($order->user)->get(route('farm.orders.show', $paid))->assertOk()->assertDontSee('id="exit-survey"', false)->assertDontSee('id="order-question"', false);
    }

    public function test_an_answer_is_kept_and_the_words_that_follow_join_it(): void
    {
        $order = FarmOrder::factory()->create(['status' => FarmOrder::STATUS_SLICED]);
        $ref = $this->postJson('/api/exit', ['reason' => 'price', 'page' => 'order', 'step' => 'o_delivery', 'trigger' => 'mouse', 'ms' => 42000, 'order' => $order->token])
            ->assertOk()->json('ref');
        $this->assertNotNull($ref);
        $answer = ExitAnswer::sole();
        $this->assertSame(['price', 'order', 'o_delivery', 'mouse', 42000, $order->id, null], [$answer->reason, $answer->page, $answer->step, $answer->trigger, $answer->ms, $answer->farm_order_id, $answer->text]);
        $event = Event::where('type', 'exit_answer')->sole();
        $this->assertSame(['tool' => 'order', 'step' => 'o_delivery', 'code' => 'price', 'order' => $order->id], $event->meta);
        $this->assertSame([$answer->id, 'exit_answer'], [$event->subject_id, $event->subject_type]);

        // the words written after the click: the same answer, no second line
        $this->postJson('/api/exit', ['reason' => 'price', 'page' => 'order', 'ref' => $ref, 'text' => '  Doprava za 99 Kč je na tak malou věc moc.  '])->assertOk()->assertJson(['ref' => $ref]);
        $this->assertSame(1, ExitAnswer::count());
        $this->assertSame('Doprava za 99 Kč je na tak malou věc moc.', $answer->fresh()->text);
        $this->assertSame(1, Event::where('type', 'exit_answer')->count());

        // a reason nobody offered, a page that is no page
        $this->postJson('/api/exit', ['reason' => 'because', 'page' => 'order'])->assertStatus(422);
        $this->postJson('/api/exit', ['reason' => 'price', 'page' => '<script>'])->assertStatus(422);
        $this->assertSame(1, ExitAnswer::count());
    }

    public function test_the_steps_of_the_window_are_taken(): void
    {
        $this->post('/api/step', ['tool' => 'figure', 'step' => 'exit_seen'])->assertNoContent();
        $this->post('/api/step', ['tool' => 'figure', 'step' => 'exit_skip'])->assertNoContent();
        $this->assertSame(2, Event::where('type', 'tool_step')->count());
    }

    public function test_the_admin_reads_the_reasons_and_the_stream_shows_them(): void
    {
        $this->post('/api/step', ['tool' => 'figure', 'step' => 'exit_seen'])->assertNoContent();
        $this->post('/api/step', ['tool' => 'order', 'step' => 'exit_seen'])->assertNoContent();
        $this->postJson('/api/exit', ['reason' => 'look', 'page' => 'figure', 'step' => 'shown', 'text' => 'Obličej není podobný'])->assertOk();
        $this->postJson('/api/exit', ['reason' => 'price', 'page' => 'order', 'step' => 'o_delivery'])->assertOk();

        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/farm/exits')->assertOk()
            ->assertSee('Proč odcházejí')
            ->assertSee('Zobrazeno')->assertSee('2×')
            ->assertSee('model nevypadá podle představ')->assertSee('Obličej není podobný')
            ->assertSee('cena je vysoká')
            ->assertSee('Na stránce objednávky');
        // an answer older than the window is left out
        ExitAnswer::query()->update(['created_at' => now()->subDays(3)]);
        $this->actingAs($admin)->get('/admin/farm/exits?window=24h')->assertOk()->assertDontSee('Obličej není podobný');

        $this->actingAs($admin)->get('/admin/farm/activity')->assertOk()
            ->assertSee('Řekl, proč odchází')->assertSee('model nevypadá podle představ')->assertSee('Obličej není podobný')
            ->assertSee('poslední krok: vidí hotový model');
        $this->actingAs($admin)->get('/admin/farm')->assertOk()->assertSee('Proč odcházejí');

        $this->actingAs(User::factory()->create())->get('/admin/farm/exits')->assertRedirect();
    }
}
