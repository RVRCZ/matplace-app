<?php

namespace Tests\Feature;

use App\Domain\Farm\Dispatcher;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\GiantPrints;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\TrophySeriesPrice;
use App\Domain\Farm\Wallet;
use App\Domain\Files\PaintedColors;
use App\Domain\Tools\ModelPainter;
use App\Domain\Tools\TrophyColors;
use App\Domain\Tools\TrophyMaker;
use App\Domain\Tools\TrophySeries;
use App\Engines\Repair\PythonTool;
use App\Jobs\PrepareFarmOrder;
use App\Mail\FarmAdminAlert;
use App\Models\CreditTransaction;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A series of trophies is ONE order (docs/AX.md §19; the owner, 6 Dec 2026, "jak mapy"): one price = pieces × the band of the figure's
 * height (`trophy_series_prices`, edited in the farm's settings), one payment, one delivery; every line of the series is a child order
 * printed in its own colours (gold, silver, bronze by the placing, the base black); a stopped piece is printed again alone. One trophy
 * goes straight to its order in gold, silver or bronze with its spools chosen. Real Python on a ready-made figure of 120 mm.
 */
final class TrophySeriesOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'engines.repair' => 'trimesh', 'farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
        Storage::fake('models');
        Storage::fake('farm');
        Storage::fake('local');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create(['email' => 'customer@example.com']);
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function python(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    private function act(): static
    {
        return $this->actingAs($this->user);
    }

    private function made(array $body): ModelFile
    {
        $r = $this->act()->postJson('/api/trophy/make', $body);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    /**
     * The S1 becomes a machine that changes spools by itself and holds the farm's silk black, gold, silver and copper; `$without`
     * leaves a colour out. The same helper as TrophySeriesPlacesTest.
     *
     * @return array<string, int> name → colour id
     */
    private function spools(array $without = []): array
    {
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        [$runner] = FarmAgent::issue('test agent');
        $s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $runner->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        $silk = fn (string $name) => FarmColor::whereHas('material', fn ($m) => $m->where('code', 'PLA')->where('finish', 'silk'))->where('name', $name)->orderBy('id')->get()->first(fn (FarmColor $c) => ! $c->isPatterned()) ?? $this->fail($name);
        $ids = [];
        $slots = $s1->slots()->orderBy('slot')->get();
        foreach (array_values(array_diff(['černá', 'zlatá', 'stříbrná', 'měděná'], $without)) as $i => $name) {
            $color = $silk($name);
            $slots[$i]->update(['farm_color_id' => $color->id, 'remaining_g' => 800, 'enabled' => true]);
            $ids[$name] = $color->id;
        }
        foreach ($slots->slice(count($ids)) as $rest) {
            $rest->update(['farm_color_id' => null, 'enabled' => false, 'remaining_g' => 0]);
        }

        return $ids;
    }

    private function piece(ModelFile $base, string $token, array $body): ModelFile
    {
        $r = $this->act()->postJson('/api/trophy/series/piece', ['file' => $base->uuid, 'token' => $token] + $body);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady(), $file->status.' '.$file->error);

        return $file;
    }

    /** @return array<string, int> the colour of every part of a painted order by the hex the design names it in */
    private function partsByHex(FarmOrder $o): array
    {
        $byHex = [];
        foreach ($o->partPlates() as $plate) {
            $byHex[strtolower((string) PaintedColors::partHex($o->modelFile, (string) $plate['part']))] = (int) $plate['color_id'];
        }

        return $byHex;
    }

    // ── one order for the whole series ──────────────────────────────────────────────────────────────

    public function test_product_price_matches_the_personalised_trophy_series_at_checkout(): void
    {
        config(['farm.product_pricing' => true]);
        $this->python();
        $this->spools();
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120]);
        $q = $this->act()->getJson('/api/trophy/'.$base->uuid.'/quote?copies=1,2')->assertOk()->json('quote');
        $this->assertEquals(3, $q['count']);
        $this->assertLessThan(3 * $q['single'], $q['total']);
        $token = 'series-token-'.uniqid();
        $pieces = [];
        foreach (['Petr', 'Anna Marie'] as $i => $name) {
            $file = $this->piece($base, $token, ['name' => $name]);
            $pieces[] = ['file' => $file->uuid, 'copies' => $i + 1];
        }
        $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => $pieces])->assertCreated();
        $order = FarmOrder::firstOrFail();
        $this->assertEquals($q['total'], $order->price_total);
        $this->assertEquals($q['total'], $order->price['series']['total']);
        $this->assertEquals(3, $order->price['series']['pieces']);
    }

    public function test_a_series_is_one_order_of_pieces_times_the_band_and_its_pieces_print_alone_in_their_colours(): void
    {
        $this->python();
        $ids = $this->spools();
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $this->assertEquals([[80, 250], [120, 350], [160, 490], [210, 690]], app(FarmSettings::class)->get('trophy_series_prices'), 'the placeholders of 6 Dec 2026');
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120]);
        $token = 'series-token-'.uniqid();
        $want = [['Jan Novák', 'kapitán', '1. místo', 'gold', 'zlatá', 1], ['Petr Svoboda', '', '1. místo', 'gold', 'zlatá', 1], ['Karel Dvořák', '', '2. místo', 'silver', 'stříbrná', 1],
            ['Ivo Tichý', '', '3. místo', 'bronze', 'měděná', 1], ['Eva Malá', 'trenérka', '', null, null, 2]];
        $pieces = [];
        foreach ($want as [$name, $second, $place, $color, , $copies]) {
            $file = $this->piece($base, $token, ['name' => $name, 'dedication' => $second] + ($place !== '' ? ['place' => $place] : []) + ($color ? ['color' => $color] : []));
            $pieces[] = ['file' => $file->uuid, 'copies' => $copies];
        }

        // the price on the page: 6 pieces of a 120 mm figure = 6 × the band up to 120 mm, whatever the print computes to; the taller base of
        // the placings in front does not move the band
        $q = $this->act()->getJson('/api/trophy/'.$base->uuid.'/quote?copies=1,1,1,1,2')->assertOk()->json('quote');
        $this->assertSame(6, $q['count']);
        $this->assertFalse($q['inquiry']);
        $this->assertEquals(350, $q['unit']);
        $this->assertEquals(2100, $q['total']);
        $this->assertEquals(120, $q['band_mm']);

        // ONE order: one price, the lines in its note and in `series`
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => $pieces])->assertCreated();
        $this->assertSame(1, FarmOrder::count());
        $order = FarmOrder::where('token', basename($r->json('order.url')))->firstOrFail();
        $this->assertSame($r->json('order.url'), $r->json('orders.0.url'));
        $this->assertTrue($order->isSeries());
        $this->assertSame(FarmOrder::KIND_PRINT, $order->kind);
        $this->assertSame(FarmOrder::STATUS_AWAITING_CHOICES, $order->status);
        $this->assertCount(5, $order->series['pieces']);
        $this->assertSame($token, $order->series['token']);
        $this->assertSame(['gold', 'gold', 'silver', 'bronze', null], array_column($order->series['pieces'], 'color'));
        $this->assertSame([1, 1, 1, 1, 2], array_column($order->series['pieces'], 'copies'));
        $this->assertStringContainsString('Karel Dvořák; 2. místo', (string) $order->note);
        $this->assertStringContainsString('2 × Eva Malá; trenérka', (string) $order->note);
        $this->assertEquals(2100, (float) $order->price_total);
        $this->assertEquals(['pieces' => 6, 'unit' => 350, 'total' => 2100], array_intersect_key($order->price['series'], array_flip(['pieces', 'unit', 'total'])));
        $this->assertSame('trophy_series', $order->price['statue']['kind']);
        // ordered twice (a second click): the same waiting order
        $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => $pieces])->assertCreated()->assertJsonPath('order.url', $r->json('order.url'));
        $this->assertSame(1, FarmOrder::count());

        // the order page: the pieces with their colours, no colour or setting to choose, the price to pay at once
        $state = $this->act()->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertTrue($state['quote']);
        $this->assertCount(5, $state['series']['pieces']);
        $this->assertSame(6, $state['series']['count']);
        $this->assertSame('Ivo Tichý; 3. místo', $state['series']['pieces'][3]['line']);
        $this->assertSame('bronze', $state['series']['pieces'][3]['color']);
        $this->assertCount(1, $state['colors'], 'the series names one colour: the pieces have their own');
        $this->assertEquals(2100, $state['colors'][0]['price']['print_total']);
        $this->act()->get("/farm/orders/{$order->token}")->assertOk()->assertSee('id="farm-series"', false)->assertSee('Ivo Tichý; 3. místo');

        // paid once, from credit, with one delivery
        CreditTransaction::create(['user_id' => $this->user->id, 'type' => CreditTransaction::TYPE_TOPUP, 'amount' => 5000, 'currency' => 'CZK']);
        Queue::fake();
        $this->act()->postJson("/farm/orders/{$order->token}/pay", ['slot' => $state['colors'][0]['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $state['colors'][0]['total']])->assertOk();
        $order->refresh();
        $this->assertNotNull($order->paid_at);
        $this->assertEquals(2100, (float) $order->price_total);
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->status, 'no approval asked by the farm: the series is queued and its pieces print as they are sliced');

        // every line is a child order of its own, in its colours, on the machine that changes spools; the series' price is the parent's alone
        $kids = $order->pieces()->get();
        $this->assertCount(5, $kids);
        $this->assertSame(5, (int) $order->plates);
        foreach ($kids as $i => $kid) {
            [$name, , $place, $color, $spool, $copies] = $want[$i];
            $this->assertTrue($kid->isSeriesPiece());
            $this->assertSame($order->id, $kid->parent_id);
            $this->assertSame($i + 1, $kid->piece);
            $this->assertSame($order->number.'-0'.($i + 1), $kid->number);
            $this->assertSame($copies, $kid->copies);
            $this->assertNull($kid->user_id);
            $this->assertNull($kid->price_total);
            $this->assertSame($name, $kid->series['name']);
            $this->assertSame(TrophySeries::printFile(ModelFile::where('uuid', $pieces[$i]['file'])->firstOrFail())->id, $kid->model_file_id, 'the piece prints its coloured twin');
            $this->assertSame($s1->id, $kid->farm_printer_id);
            $this->assertTrue($kid->isByParts(), $name);
            $byHex = $this->partsByHex($kid);
            $this->assertSame($ids['černá'], $byHex['#1b1b1d'], $name.': the base black');
            if ($color) {
                $this->assertSame($ids[$spool], $byHex[TrophyColors::HEX[$color]], $name.': the figure and the lettering in the colour of the placing');
            } else {
                $this->assertSame($ids['zlatá'], $byHex['#d4a531'], 'a piece without a placing in the trophy\'s own colours: the name gold');
            }
        }
        $this->assertSame(FarmOrder::STATUS_UPLOADED, $kids[0]->status);
        $this->assertSame('checking', $kids[0]->stage, 'the first piece is being sliced, the others wait their turn');
        Queue::assertPushed(PrepareFarmOrder::class, 1);

        // the first piece really slices on one plate of the changer machine, and goes to its queue; the next one starts slicing
        app()->call([new PrepareFarmOrder($kids[0]->id), 'handle']);
        $first = $kids[0]->refresh();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $first->status, (string) $first->error.' '.(string) $first->error_detail);
        $this->assertTrue($first->onePlate());
        $this->assertSame('checking', $kids[1]->refresh()->stage);
        // it waits in the machine's own queue (the series itself never does), only while the series is queued
        $queue = app(Dispatcher::class)->queue($s1);
        $this->assertTrue($queue->contains('id', $first->id));
        $this->assertFalse($queue->contains('id', $order->id));
        // … and is no giant statue's part that any machine may take
        $this->assertNull(app(GiantPrints::class)->take($s1));

        $flow = app(OrderFlow::class);
        // printing: the series prints with it; the printer stops it: the piece waits alone, the series goes on
        $flow->move($first, FarmOrder::STATUS_PRINTING, 'agent');
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->refresh()->status);
        $flow->fail($first->refresh(), 'print_failed', 'agent');
        $this->assertSame(FarmOrder::STATUS_STOPPED, $first->refresh()->status);
        $this->assertSame(FarmOrder::STATUS_PRINTING, $order->refresh()->status);
        // the admin sees the series with its pieces and prints the stopped one again, alone
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->get('/admin/farm/orders/'.$order->token)->assertOk()->assertSee('data-series-admin', false)->assertSee($first->number)->assertSee('vytisknout znovu');
        $this->actingAs($admin)->get('/admin/farm/orders/'.$first->token)->assertOk()->assertSee('data-piece-of', false)->assertSee('série trofejí');
        $this->actingAs($admin)->post('/admin/farm/orders/'.$first->token.'/reprint')->assertRedirect();
        $this->assertSame(FarmOrder::STATUS_QUEUED, $first->refresh()->status);
        $this->assertSame(1, (int) $first->reprints);
        foreach ($kids->slice(1) as $kid) {
            $this->assertNotSame(FarmOrder::STATUS_QUEUED, $kid->refresh()->status, 'the others were not touched');
        }

        // every piece printed: the series is done (and its money captured) with its last piece
        foreach ($order->pieces()->get() as $kid) {
            if ($kid->status === FarmOrder::STATUS_UPLOADED) {
                $flow->move($kid, FarmOrder::STATUS_SLICED, 'system');
                $flow->move($kid->refresh(), FarmOrder::STATUS_QUEUED, 'system');
            }
            $flow->move($kid->refresh(), FarmOrder::STATUS_PRINTING, 'agent');
            $this->assertNotSame(FarmOrder::STATUS_DONE, $order->refresh()->status);
            $flow->plateFinished($kid->refresh(), 'agent');
        }
        $this->assertSame(FarmOrder::STATUS_DONE, $order->refresh()->status);
        $this->assertSame(5, (int) $order->plates_done);
        $state = $this->act()->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertSame(5, $state['series']['done']);
        $this->assertSame('done', $state['series']['pieces'][4]['state']);
    }

    public function test_a_paid_series_waits_for_the_approval_with_its_pieces_and_a_cancel_takes_them_all(): void
    {
        $this->python();
        $this->spools();
        app(FarmSettings::class)->set('require_approval', true);
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 80]);
        $token = 'series-token-'.uniqid();
        $a = $this->piece($base, $token, ['name' => 'Jan', 'place' => '1.', 'color' => 'gold']);
        $b = $this->piece($base, $token, ['name' => 'Petr', 'place' => '2.', 'color' => 'silver']);
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => [['file' => $a->uuid, 'copies' => 2], ['file' => $b->uuid, 'copies' => 1]]])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('order.url')))->firstOrFail();
        $this->assertEquals(3 * 250, (float) $order->price_total, '80 mm: the first band');
        CreditTransaction::create(['user_id' => $this->user->id, 'type' => CreditTransaction::TYPE_TOPUP, 'amount' => 5000, 'currency' => 'CZK']);
        $state = $this->act()->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        Queue::fake();
        $this->act()->postJson("/farm/orders/{$order->token}/pay", ['slot' => $state['colors'][0]['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $state['colors'][0]['total']])->assertOk();
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_PAID, $order->status, 'the farm asks for approvals');
        $kids = $order->pieces()->get();
        $this->assertCount(2, $kids);
        $flow = app(OrderFlow::class);
        $flow->move($kids[0], FarmOrder::STATUS_SLICED, 'system');
        $flow->move($kids[0]->refresh(), FarmOrder::STATUS_QUEUED, 'system');
        // sliced and queued, but not in the machine's queue before the series is approved
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $this->assertFalse(app(Dispatcher::class)->queue($s1)->contains('id', $kids[0]->id));
        $this->assertSame('approval', app(Dispatcher::class)->estimate($order->refresh(), app(FarmSettings::class))['blocked']);
        $flow->approve($order->refresh(), 1);
        $this->assertSame(FarmOrder::STATUS_QUEUED, $order->refresh()->status);
        $this->assertTrue(app(Dispatcher::class)->queue($s1)->contains('id', $kids[0]->id));

        // the customer cancels the series: every piece goes with it and the money comes back
        $before = app(Wallet::class)->balance($this->user)->amount;
        $this->act()->postJson("/farm/orders/{$order->token}/cancel")->assertOk();
        $this->assertSame(FarmOrder::STATUS_CANCELLED, $order->refresh()->status);
        $this->assertSame([FarmOrder::STATUS_CANCELLED, FarmOrder::STATUS_CANCELLED], $order->pieces()->pluck('status')->all());
        $this->assertEqualsWithDelta($before + 750, app(Wallet::class)->balance($this->user)->amount, 0.01);
    }

    // ── the bands ───────────────────────────────────────────────────────────────────────────────────

    public function test_the_admin_edits_the_bands_of_a_series_next_to_the_statue_prices_and_a_size_without_a_band_is_an_inquiry(): void
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $settings = app(FarmSettings::class)->all();
        $form = ['topup_amounts' => implode(', ', $settings['topup_amounts']), 'qualities' => json_encode($settings['qualities']), 'strengths' => json_encode($settings['strengths']), 'delivery_modes' => $settings['delivery_modes']]
            + array_intersect_key($settings, array_flip(['hourly_rate', 'vat_percent', 'rounding', 'max_upload_mb', 'daily_slices_per_user', 'min_model_mm', 'bed_margin_mm', 'fixed_fee', 'min_price', 'topup_min', 'topup_max', 'generation_price', 'changeover_minutes', 'offline_after_seconds', 'terms_version', 'admin_email', 'shorts_publish_hour']));

        $page = $this->actingAs($admin)->get('/admin/farm/settings')->assertOk()->assertSee('name="trophy_series_prices"', false)->getContent();
        $this->assertLessThan(strpos($page, 'name="trophy_series_prices"'), strpos($page, 'name="statue_prices"'), 'right under the statue prices');
        $this->actingAs($admin)->post('/admin/farm/settings', $form + ['trophy_series_prices' => '[[100, 300], [150, 420.5]]'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals([[100, 300], [150, 420.5]], app(FarmSettings::class)->get('trophy_series_prices'));
        foreach (['not json', '{"a":1}', '[[100]]', '[[0, 500]]', '[[100, "x"]]', '[100, 500]'] as $bad) {
            $this->actingAs($admin)->post('/admin/farm/settings', $form + ['trophy_series_prices' => $bad])->assertSessionHasErrors('trophy_series_prices');
        }
        $this->assertEquals([[100, 300], [150, 420.5]], app(FarmSettings::class)->get('trophy_series_prices'));
        // a form without the box (an older one) keeps them; the statue prices are untouched
        $this->actingAs($admin)->post('/admin/farm/settings', $form)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals([[100, 300], [150, 420.5]], app(FarmSettings::class)->get('trophy_series_prices'));
        $this->assertEquals([[100, 490], [150, 690], [200, 990], [250, 1490]], app(FarmSettings::class)->get('statue_prices'));

        $prices = app(TrophySeriesPrice::class);
        $this->assertSame([100.0, 300.0], $prices->bandFor(80));
        $this->assertSame([100.0, 300.0], $prices->bandFor(101.5), 'the tolerance of the statues: 2 %');
        $this->assertSame([150.0, 420.5], $prices->bandFor(120));
        $this->assertNull($prices->bandFor(160), 'over the last band: no price');
        $this->actingAs($admin)->post('/admin/farm/settings', $form + ['trophy_series_prices' => '[]'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], app(FarmSettings::class)->get('trophy_series_prices'));
        $this->assertNull(app(TrophySeriesPrice::class)->bandFor(80));
    }

    public function test_a_figure_the_bands_do_not_reach_goes_to_an_inquiry_and_nothing_is_ordered(): void
    {
        $this->python();
        app(FarmSettings::class)->set('trophy_series_prices', [[100, 300]]);
        $base = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120]);
        $q = $this->act()->getJson('/api/trophy/'.$base->uuid.'/quote?copies=3')->assertOk()->json('quote');
        $this->assertTrue($q['inquiry']);
        $this->assertEqualsWithDelta(120, $q['size_mm'], 0.5);
        // one trophy the bands do not reach keeps the statue price of its size (120 mm: 690 Kč)
        $one = $this->act()->getJson('/api/trophy/'.$base->uuid.'/quote?copies=1')->assertOk()->json('quote');
        $this->assertFalse($one['inquiry']);
        $this->assertEquals(690, $one['total']);

        $token = 'series-token-'.uniqid();
        $piece = $this->piece($base, $token, ['name' => 'Petr']);
        $body = ['token' => $token, 'pieces' => [['file' => $piece->uuid, 'copies' => 3]]];
        $this->act()->postJson('/api/trophy/series/order', $body)->assertStatus(422)->assertJsonPath('error', 'series_inquiry');
        $this->assertSame(0, FarmOrder::count());
        $this->act()->postJson('/api/trophy/series/inquiry', $body + ['email' => 'club@example.com', 'consent' => true])->assertCreated();
        Mail::assertQueued(FarmAdminAlert::class);
        $this->assertSame(0, FarmOrder::count());

        // a band that reaches it: the very same series is ordered
        app(FarmSettings::class)->set('trophy_series_prices', [[100, 300], [130, 400]]);
        $this->act()->postJson('/api/trophy/series/order', $body)->assertCreated();
        $this->assertEquals(1200, (float) FarmOrder::firstOrFail()->price_total);
    }

    // ── one trophy in gold, silver or bronze ────────────────────────────────────────────────────────

    public function test_one_trophy_is_ordered_in_silver_with_its_spools_chosen_and_without_the_spool_the_order_page_picks(): void
    {
        $this->python();
        $ids = $this->spools();
        $this->assertTrue(TrophyColors::offer()['silver']['available']);
        $file = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'style' => 'smooth', 'target_mm' => 120, 'figure_color' => 'silver']);
        $this->assertSame('silver', $file->tool_params['figure_color']);
        $r = $this->act()->postJson('/api/trophy/order', ['file' => $file->uuid, 'color' => 'silver'])->assertCreated();
        $r->assertJsonPath('color', 'silver')->assertJsonPath('color_missing', null);
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertFalse($order->isSeries());
        $this->assertSame(ModelPainter::twinOf($file)->id, $order->model_file_id, 'the coloured twin is what prints');
        $this->assertTrue($order->isByParts());
        $byHex = $this->partsByHex($order);
        $this->assertSame($ids['stříbrná'], $byHex[TrophyColors::HEX['silver']], 'the figure and the lettering silver');
        $this->assertSame($ids['černá'], $byHex['#1b1b1d'], 'the base black');
        $this->assertSame(FarmPrinter::where('key', 'kobra-s1-01')->value('id'), $order->farm_printer_id);
        // one trophy: the band of its figure (120 mm: 350 Kč, since 8 Dec 2026), the order page opens with the colours set and the price to pay
        $state = $this->act()->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertEquals(350, $state['price']['print_total']);
        $this->assertTrue($state['by_parts']);
        $this->assertEqualsCanonicalizing([$ids['stříbrná'], $ids['černá']], array_values(array_unique(array_map(fn ($p) => (int) $p['color_id'], $state['parts']))));

        // the farm has no silver now: the order is made all the same, its colours left to the order page, and the answer says why
        FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail()->slots()->where('farm_color_id', $ids['stříbrná'])->update(['remaining_g' => 10]);
        $this->assertFalse(TrophyColors::offer()['silver']['available']);
        $r = $this->act()->postJson('/api/trophy/order', ['file' => $file->uuid, 'color' => 'silver'])->assertCreated();
        $r->assertJsonPath('color', null)->assertJsonPath('color_missing', 'silver');
        $plain = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertFalse($plain->isByParts());
        $this->assertNull($plain->farm_color_id);
        // "Jiná barva": no colour asked, the order page as for any model
        $r = $this->act()->postJson('/api/trophy/order', ['file' => $file->uuid])->assertCreated()->assertJsonPath('color_missing', null);
        $this->act()->postJson('/api/trophy/order', ['file' => $file->uuid, 'color' => 'green'])->assertStatus(422);
        // somebody else's trophy is not ordered
        $this->actingAs(User::factory()->create())->postJson('/api/trophy/order', ['file' => $file->uuid, 'color' => 'gold'])->assertNotFound();
    }

    // ── the stage shows the first piece; the colour under the price colours the pieces without one (§19.6) ──

    /**
     * The owner, 6 Dec 2026: a single trophy "2. místo" in silver, then lines added to the series – the lettering turned to "1. místo" while
     * the colour stayed silver. Now the stage is the first piece exactly as series/piece makes it (its text, its placing's colour), a null
     * colour takes the single trophy's silver away, and the pieces without a colour of their own come in the colour chosen under the price
     * (the page sends it with each such piece) – in the order and its child orders too.
     */
    public function test_the_stage_is_the_first_piece_and_the_pieces_without_a_colour_take_the_one_under_the_price(): void
    {
        $this->python();
        $ids = $this->spools();
        $single = $this->made(['figure' => 'chess_3', 'name' => '2. místo', 'style' => 'smooth', 'target_mm' => 80, 'pedestal_h' => 30, 'figure_color' => 'silver']);
        $this->assertSame('silver', $single->tool_params['figure_color']);

        // nothing said about the colour keeps it; null takes it away (the server never kept a colour the page took away)
        $kept = $this->act()->postJson('/api/trophy/'.$single->uuid.'/base', ['name' => 'Jiný nápis', 'pedestal_h' => 30])->assertCreated();
        $this->assertSame('silver', ModelFile::where('uuid', $kept->json('file.uuid'))->firstOrFail()->tool_params['figure_color']);
        $plain = $this->act()->postJson('/api/trophy/'.$single->uuid.'/base', ['name' => '2. místo', 'pedestal_h' => 30, 'figure_color' => null])->assertCreated();
        $plain = ModelFile::where('uuid', $plain->json('file.uuid'))->firstOrFail();
        $this->assertArrayNotHasKey('figure_color', (array) $plain->tool_params);
        $this->assertArrayNotHasKey('figure_color', TrophyMaker::state($plain));

        // the lines "Jan Novák; kapitán; 1. místo", "Petr Svoboda", "Eva Malá" with silver chosen under the price: the stage (what options() sends)
        // is the first piece, gold by its placing, on the series' taller base
        $first = ['name' => 'Jan Novák', 'dedication' => 'kapitán', 'place' => '1. místo'];
        $r = $this->act()->postJson('/api/trophy/'.$single->uuid.'/base', $first + ['pedestal' => 'square', 'style' => 'smooth', 'target_mm' => 80, 'pedestal_h' => 30, 'sides' => [], 'figure_color' => 'gold', 'series_placed' => true])->assertCreated();
        $stage = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($stage->refresh()->isReady(), (string) $stage->error);

        $token = 'series-token-'.uniqid();
        $jan = $this->piece($stage, $token, $first + ['place_side' => 'front', 'color' => 'gold', 'series_placed' => true]);
        $petr = $this->piece($stage, $token, ['name' => 'Petr Svoboda', 'dedication' => '', 'color' => 'silver', 'series_placed' => true]);
        $eva = $this->piece($stage, $token, ['name' => 'Eva Malá', 'dedication' => '', 'color' => 'silver', 'series_placed' => true]);

        // the first piece is what the stage showed: the same lines, placing, colour and base, the same colours of its twin
        $keys = array_flip(['pedestal', 'target_mm', 'pedestal_h', 'name', 'dedication', 'style', 'faces', 'place', 'series_placed', 'figure_color']);
        $this->assertSame(array_intersect_key(TrophyMaker::state($stage), $keys), array_intersect_key(TrophyMaker::state($jan), $keys));
        $this->assertSame('gold', TrophyMaker::state($jan)['figure_color']);
        $this->assertSame('1. místo', TrophyMaker::state($jan)['place']);
        $this->assertSame(ModelPainter::twinOf($stage)->tool_params['paint']['palette'], ModelPainter::twinOf($jan)->tool_params['paint']['palette']);
        $this->assertContains(TrophyColors::HEX['gold'], ModelPainter::twinOf($jan)->tool_params['paint']['palette']);
        // the pieces without a placing are silver as the list said, never the colour of the trophy on the stage
        foreach ([$petr, $eva] as $p) {
            $this->assertSame('silver', TrophyMaker::state($p)['figure_color']);
            $this->assertSame('silver', $p->tool_params['trophy_piece']['color']);
            $this->assertContains(TrophyColors::HEX['silver'], ModelPainter::twinOf($p)->tool_params['paint']['palette']);
        }

        // ONE order with the colours of the list; paid: the child orders print them (silver figure and lettering, the black base)
        $pieces = [['file' => $jan->uuid, 'copies' => 1], ['file' => $petr->uuid, 'copies' => 1], ['file' => $eva->uuid, 'copies' => 1]];
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => $pieces])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('order.url')))->firstOrFail();
        $this->assertSame(['gold', 'silver', 'silver'], array_column($order->series['pieces'], 'color'));
        $this->assertEquals(3 * 250, (float) $order->price_total);
        CreditTransaction::create(['user_id' => $this->user->id, 'type' => CreditTransaction::TYPE_TOPUP, 'amount' => 5000, 'currency' => 'CZK']);
        $state = $this->act()->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertSame(['gold', 'silver', 'silver'], array_column($state['series']['pieces'], 'color'));
        Queue::fake();
        $this->act()->postJson("/farm/orders/{$order->token}/pay", ['slot' => $state['colors'][0]['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $state['colors'][0]['total']])->assertOk();
        $kids = $order->refresh()->pieces()->get();
        $this->assertCount(3, $kids);
        foreach ([[0, 'gold', 'zlatá'], [1, 'silver', 'stříbrná'], [2, 'silver', 'stříbrná']] as [$i, $color, $spool]) {
            $byHex = $this->partsByHex($kids[$i]);
            $this->assertSame($ids[$spool], $byHex[TrophyColors::HEX[$color]], $kids[$i]->series['name'].': the figure and the lettering '.$color);
            $this->assertSame($ids['černá'], $byHex['#1b1b1d'], $kids[$i]->series['name'].': the base black');
        }
    }

    public function test_the_trophy_starts_smooth_and_the_page_says_what_the_stage_shows(): void
    {
        // the owner, 6 Dec 2026: smooth by default; faceted only when asked
        $this->assertSame('smooth', TrophyMaker::DEFAULT_STYLE);
        $this->assertSame('smooth', TrophyMaker::clean([])['style']);
        $this->assertNull(TrophyMaker::clean([])['faces']);
        $this->assertSame('lowpoly', TrophyMaker::clean(['style' => 'lowpoly'])['style']);
        $this->assertSame(TrophyMaker::FACES_DEFAULT, TrophyMaker::clean(['style' => 'lowpoly'])['faces']);
        foreach (['cs', 'en', 'es'] as $locale) {
            app()->setLocale($locale);
            $html = $this->get($locale === 'cs' ? '/tools/trophy' : '/'.$locale.'/tools/trophy')->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/name="trophy_style" value="smooth" checked/', $html, $locale);
            $this->assertDoesNotMatchRegularExpression('/name="trophy_style" value="lowpoly" checked/', $html, $locale);
            $this->assertLessThan(strpos($html, 'value="lowpoly"'), strpos($html, 'value="smooth"'), 'smooth first');
            foreach (['id="trophy-series-preview"', 'id="trophy-series-tint"', 'id="trophy-text-series"'] as $el) {
                $this->assertStringContainsString($el, $html, $locale);
            }
            foreach (['trophy.series.preview', 'trophy.series.preview.one', 'trophy.series.tint', 'trophy.text.series'] as $k) {
                $this->assertNotSame($k, __($k), $locale.' '.$k);
            }
            $this->assertStringContainsString(e(__('trophy.text.series')), $html, $locale);
            $this->assertDoesNotMatchRegularExpression('/>\s*trophy\.[a-z_.]+\s*</', $html, $locale);
        }
        app()->setLocale('cs');
    }

    // ── the tournament set (§20): gold, silver, bronze for the winners, identical pieces for the participants ──

    /** The S1 with black, gold, silver and white: the participants' colour the page starts with is white. */
    private function tournamentSpools(): array
    {
        $ids = $this->spools(['měděná']);
        $white = FarmColor::whereHas('material', fn ($m) => $m->where('code', 'PLA')->where('finish', 'silk'))->whereRaw('lower(hex) = ?', ['#f4f4f2'])->orderBy('id')->get()->first(fn (FarmColor $c) => ! $c->isPatterned()) ?? $this->fail('white silk');
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        $s1->slots()->orderBy('slot')->get()[3]->update(['farm_color_id' => $white->id, 'remaining_g' => 800, 'enabled' => true]);
        // twelve trophies of 120 mm reserve far more than one spool of 800 g: full boxes of every colour
        $s1->slots()->update(['remaining_g' => 9000]);

        return $ids + ['bílá' => $white->id];
    }

    /**
     * The owner, 6 Dec 2026: a tournament wants 1 gold and 1 silver trophy for the winners, each with its own lines, and 10 identical
     * pieces for the participants with their common lines in a colour picked in the entry form (white, never black). One order of 12
     * pieces at the series price of 12; its child orders: gold, silver and the participants' (10 copies) in white, all on the black base.
     * The stage switched to "Účastník" is that piece exactly as it is made.
     */
    public function test_a_tournament_of_one_gold_one_silver_and_ten_participants_is_one_order_of_twelve(): void
    {
        $this->python();
        $ids = $this->tournamentSpools();
        $white = TrophyColors::PARTICIPANT_DEFAULT_HEX;
        $fit = $this->act()->getJson('/api/trophy/fit?names='.urlencode("Jan Novák; vítěz\nPetr Svoboda; 2. místo\n".str_repeat("Turnaj Plzeň 2027; účastník\n", 10)).'&target_mm=120')->assertOk()->json();
        $this->assertSame(12, $fit['pieces']);
        $this->assertSame($white, $fit['others']['default'], 'the participants start white');
        $this->assertSame(['gold', 'silver', $white], array_column($fit['others']['list'], 'key'), 'no bronze loaded, no black ever');

        // the page starts with the gold trophy: the stage is made gold
        $gold = $this->made(['figure' => 'chess_3', 'name' => 'Jan Novák', 'dedication' => 'vítěz', 'style' => 'smooth', 'target_mm' => 120, 'pedestal_h' => 30, 'figure_color' => 'gold']);
        $this->assertSame('gold', $gold->tool_params['figure_color']);
        // one piece: the band of its figure; the set of 12: the same band per piece at once
        $this->assertEquals(350, $this->act()->getJson('/api/trophy/'.$gold->uuid.'/quote?copies=1')->assertOk()->json('quote.total'));
        $q = $this->act()->getJson('/api/trophy/'.$gold->uuid.'/quote?copies=1,1,10')->assertOk()->json('quote');
        $this->assertSame(12, $q['count']);
        $this->assertEquals(350, $q['unit']);
        $this->assertEquals(12 * 350, $q['total']);
        $this->assertEquals(350, $q['unit'], 'a piece of the set costs what one trophy costs');

        // the switch over the stage on "Účastník": the stage made with the participants' lines and colour (what options() sends)
        $crowd = ['name' => 'Turnaj Plzeň 2027', 'dedication' => 'účastník'];
        $r = $this->act()->postJson('/api/trophy/'.$gold->uuid.'/base', $crowd + ['pedestal' => 'square', 'style' => 'smooth', 'target_mm' => 120, 'pedestal_h' => 30, 'sides' => [], 'place' => '', 'figure_color' => $white, 'series_placed' => false])->assertCreated();
        $stage = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertSame($white, $stage->tool_params['figure_color']);
        $this->assertContains($white, ModelPainter::twinOf($stage)->tool_params['paint']['palette']);

        $token = 'series-token-'.uniqid();
        $own = ['own_lines' => true, 'series_placed' => false];
        $a = $this->piece($stage, $token, ['name' => 'Jan Novák', 'dedication' => 'vítěz', 'color' => 'gold'] + $own);
        $b = $this->piece($stage, $token, ['name' => 'Petr Svoboda', 'dedication' => '2. místo', 'color' => 'silver'] + $own);
        $c = $this->piece($stage, $token, $crowd + ['color' => $white] + $own);
        // the participants' piece is the stage of "Účastník": the same lines, colour and base, the same colours of its twin
        $keys = array_flip(['pedestal', 'target_mm', 'pedestal_h', 'name', 'dedication', 'style', 'figure_color']);
        $this->assertSame(array_intersect_key(TrophyMaker::state($stage), $keys), array_intersect_key(TrophyMaker::state($c), $keys));
        $this->assertSame(ModelPainter::twinOf($stage)->tool_params['paint']['palette'], ModelPainter::twinOf($c)->tool_params['paint']['palette']);
        $this->assertSame('Petr Svoboda', TrophyMaker::state($b)['name']);
        // a piece of the set with empty lines has none (never the lines of the trophy on the stage)
        $blank = $this->piece($stage, 'series-token-'.uniqid(), ['color' => $white] + $own);
        $this->assertSame('', TrophyMaker::state($blank)['name']);
        $this->assertSame('', TrophyMaker::state($blank)['dedication']);

        $pieces = [['file' => $a->uuid, 'copies' => 1], ['file' => $b->uuid, 'copies' => 1], ['file' => $c->uuid, 'copies' => 10]];
        $r = $this->act()->postJson('/api/trophy/series/order', ['token' => $token, 'pieces' => $pieces])->assertCreated();
        $this->assertSame(1, FarmOrder::count());
        $order = FarmOrder::where('token', basename($r->json('order.url')))->firstOrFail();
        $this->assertSame(['gold', 'silver', $white], array_column($order->series['pieces'], 'color'));
        $this->assertSame([1, 1, 10], array_column($order->series['pieces'], 'copies'));
        $this->assertEquals(12 * 350, (float) $order->price_total);
        $this->assertStringContainsString('10 × Turnaj Plzeň 2027; účastník', (string) $order->note);
        $state = $this->act()->getJson("/farm/orders/{$order->token}/status")->assertOk()->json();
        $this->assertSame(12, $state['series']['count']);
        $this->act()->get("/farm/orders/{$order->token}")->assertOk()->assertSee('Turnaj Plzeň 2027; účastník')->assertSee('bílá');

        CreditTransaction::create(['user_id' => $this->user->id, 'type' => CreditTransaction::TYPE_TOPUP, 'amount' => 10000, 'currency' => 'CZK']);
        Queue::fake();
        $this->act()->postJson("/farm/orders/{$order->token}/pay", ['slot' => $state['colors'][0]['slot'], 'delivery' => 'pickup', 'terms' => true, 'expected_total' => $state['colors'][0]['total']])->assertOk();
        $kids = $order->refresh()->pieces()->get();
        $this->assertCount(3, $kids, 'one child order per kind: the identical participants are one child of 10 copies');
        $this->assertSame([1, 1, 10], $kids->pluck('copies')->all());
        foreach ([[0, TrophyColors::HEX['gold'], 'zlatá', 'Jan Novák'], [1, TrophyColors::HEX['silver'], 'stříbrná', 'Petr Svoboda'], [2, $white, 'bílá', 'Turnaj Plzeň 2027']] as [$i, $hex, $spool, $name]) {
            $this->assertSame($name, $kids[$i]->series['name']);
            $byHex = $this->partsByHex($kids[$i]);
            $this->assertSame($ids[$spool], $byHex[$hex], $name.': the figure and the lettering '.$spool);
            $this->assertSame($ids['černá'], $byHex['#1b1b1d'], $name.': the base black');
        }
        $this->actingAs(tap(User::factory()->create())->setRole(User::ROLE_ADMIN, true))->get('/admin/farm/orders/'.$order->token)->assertOk()->assertSee('bílá');
    }

    public function test_the_colours_of_a_tournament_are_the_medals_and_the_farms_spools_but_never_black(): void
    {
        $this->assertNull(TrophyColors::others()['default'], 'nothing loaded: no colour, the usual colours of the trophy');
        $this->tournamentSpools();
        $others = TrophyColors::others();
        $this->assertSame('#f4f4f2', $others['default']);
        $this->assertNotContains('#1b1b1d', array_column($others['list'], 'hex'));
        $this->assertSame('#abcdef', TrophyColors::known('#ABCDEF'));
        $this->assertSame('gold', TrophyColors::known('gold'));
        $this->assertNull(TrophyColors::known('green'));
        $this->assertNull(TrophyColors::known('#12345'));
        $this->assertSame('#f4f4f2', TrophyColors::hex('#f4f4f2'));
        $this->assertSame('bílá', TrophyColors::label('#f4f4f2'));
        $this->assertSame('zlatá', TrophyColors::label('gold'));
        $this->assertNotNull(TrophyColors::spool('#f4f4f2'));
        $this->act()->postJson('/api/trophy/series/piece', ['file' => (string) Str::uuid(), 'token' => 'series-token-'.uniqid(), 'color' => 'green'])->assertStatus(422)->assertJsonValidationErrors('color');
    }

    public function test_the_page_starts_with_the_gold_trophy_and_offers_silver_bronze_and_the_participants(): void
    {
        $this->tournamentSpools();
        foreach (['cs' => ['Trofeje pro vítěze', 'Účastník', 'jedna objednávka'], 'en' => ['Trophies for the winners', 'Participant', 'one order'], 'es' => ['Trofeos para los ganadores', 'Participante', 'un solo pedido']] as $locale => [$medals, $crowd, $one]) {
            app()->setLocale($locale);
            $html = $this->get($locale === 'cs' ? '/tools/trophy' : '/'.$locale.'/tools/trophy')->assertOk()->getContent();
            $this->assertStringContainsString($medals, __('trophy.set.medals'));
            $this->assertStringContainsString($crowd, __('trophy.view.crowd'));
            $this->assertStringContainsString($one, __('trophy.go.hint'));
            $this->assertMatchesRegularExpression('/data-medal="gold" aria-pressed="true"/', $html, 'gold on from the start');
            $this->assertMatchesRegularExpression('/data-medal="silver" aria-pressed="false"/', $html);
            $this->assertMatchesRegularExpression('/data-medal="bronze" aria-pressed="false"/', $html);
            foreach (['id="trophy-name-silver"', 'id="trophy-ded-bronze"', 'id="trophy-count"', 'id="trophy-crowd-name"', 'id="trophy-crowd-ded"', 'id="trophy-view"', 'data-view="crowd"', 'id="trophy-ask-count"'] as $el) {
                $this->assertStringContainsString($el, $html, $locale.' '.$el);
            }
            // the participants' colour: white ticked, no black offered; the colour picker under the price is gone
            $this->assertMatchesRegularExpression('/name="trophy_crowd_color" value="#f4f4f2" checked/', $html);
            $this->assertStringNotContainsString('value="#1b1b1d"', $html);
            $this->assertStringNotContainsString('name="trophy_tint"', $html);
            // the first step comes before the series with names, which says it replaces the set
            $this->assertLessThan(strpos($html, 'id="trophy-names"'), strpos($html, 'id="trophy-set"'));
            $this->assertStringContainsString(e(__('trophy.series.replaces')), $html, $locale);
            $this->assertStringContainsString(e(__('trophy.set.sides')), $html, $locale);
            foreach (['trophy.set.medals.note', 'trophy.set.count', 'trophy.set.count.note', 'trophy.set.crowd.color', 'trophy.set.crowd.color.names', 'trophy.set.total', 'trophy.set.last', 'trophy.view.label', 'trophy.set.ask.gold', 'trophy.set.ask.more'] as $k) {
                $this->assertNotSame($k, __($k), $locale.' '.$k);
            }
            $this->assertDoesNotMatchRegularExpression('/>\s*trophy\.[a-z_.]+\s*</', $html, $locale);
        }
        app()->setLocale('cs');
    }
}
