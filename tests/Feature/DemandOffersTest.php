<?php

namespace Tests\Feature;

use App\Domain\Demands\DemandOffers;
use App\Domain\Demands\DemandPrice;
use App\Domain\Farm\FarmSettings;
use App\Domain\Mail\MailboxWatch;
use App\Engines\Ai\FakeAssistant;
use App\Engines\Mail\FakeMailbox;
use App\Mail\DemandAlert;
use App\Mail\NewMailAlert;
use App\Models\Demand;
use App\Models\Intake;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Demands seen in groups and their offers, a dry run (docs/AY.md): a post becomes a tool, a price of the farm's own
 * tiers, a link that opens the tool with the wish filled in and the words of a reply; the operator rates the offer;
 * a post that came by mail reaches the owner; nothing is ever sent to the author.
 */
class DemandOffersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakeMailbox::reset();
        FakeAssistant::reset();
        Mail::fake();
        Cache::forget(MailboxWatch::CACHE);
        config(['farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'watch.demands.enabled' => true]);
        app(FarmSettings::class)->set('statue_prices', [[100, 490], [150, 690], [200, 990], [250, 1490]]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);
        $admin->setRole(User::ROLE_ADMIN, true);

        return $admin;
    }

    /** What the three questions are answered with: a post asking for a figurine of a dog, 15 cm. */
    private function answers(array $route = [], ?string $reply = null, bool $isDemand = true): void
    {
        FakeAssistant::$answers[DemandOffers::KIND_READ] = ['is_demand' => $isDemand, 'wish' => $isDemand ? 'Hledám někoho, kdo by udělal sošku našeho psa podle fotky, asi 15 cm.' : 'Prodám tiskárnu.',
            'author' => 'Jana Nováková', 'group' => '3D tisk CZ/SK', 'url' => 'https://www.facebook.com/groups/1/posts/2', 'reason' => $isDemand ? 'Chce sošku psa na zakázku.' : 'Prodává tiskárnu.'];
        FakeAssistant::$answers[DemandOffers::KIND_ROUTE] = $route + ['route' => 'tool', 'tool_key' => 'pet',
            'params' => ['size_mm' => 150, 'colors' => [], 'copies' => null, 'text' => null, 'place' => null, 'kind' => 'realistic', 'decor' => null, 'text2' => null, 'number' => null, 'shape' => null],
            'summary' => ['cs' => 'Z fotky uděláme sošku pejska na podstavci, vysokou 15 cm.', 'en' => 'A figurine of the dog.', 'es' => 'Una figura del perro.'],
            'questions' => [], 'alternatives' => [], 'reason' => 'A pet figurine from a photo.', 'prompt_en' => '', 'photo' => 'none', 'confidence' => 0.9];
        FakeAssistant::$answers[DemandOffers::KIND_REPLY] = fn (string $system, string $user) => [
            'reply' => $reply ?? 'Dobrý den, sošku pejska podle fotky umíme, 15 cm vyjde na 690 Kč. Fotku nahrajete tady:'."\n".(preg_match('#<link>(.+)</link>#', $user, $m) ? $m[1] : ''),
            'note' => 'Ověřit velikost.',
        ];
    }

    public function test_a_pasted_post_becomes_an_offer_with_the_tier_price_and_a_link_that_opens_the_tool(): void
    {
        $this->answers();
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/demands', ['raw' => 'Dobrý den, hledám někoho, kdo by udělal sošku našeho psa podle fotky, asi 15 cm. Děkuji', 'group_name' => 'Tisk na zakázku'])
            ->assertRedirect();

        $d = Demand::firstOrFail();
        $this->assertSame([Demand::STATUS_OFFERED, 'tool', 'pet', 150], [$d->status, $d->route, $d->tool_key, $d->params['size_mm']]);
        // the price is the farm's tier for 150 mm, not a number of the model's
        $this->assertSame([DemandPrice::FIXED, 690.0, '690 Kč'], [$d->price['kind'], (float) $d->price['unit'], str_replace("\u{00A0}", ' ', $d->priceLine())]);
        // what the form said stays, what it did not say comes from the post
        $this->assertSame(['Tisk na zakázku', 'Jana Nováková', 'https://www.facebook.com/groups/1/posts/2'], [$d->group_name, $d->author, $d->source_url]);
        // the link: the tool's page with an intake of the demand's own, marked for the statistics
        $intake = Intake::findOrFail($d->intake_id);
        $this->assertSame(['pet', 'tool', $d->id], [$intake->tool_key, $intake->route, $intake->answer['demand']]);
        $this->assertStringContainsString('intake='.$intake->token, $d->offer_url);
        $this->assertStringContainsString('utm_content=d'.$d->id, $d->offer_url);
        $this->assertStringContainsString($d->offer_url, $d->reply);
        $this->assertSame(3, count(FakeAssistant::$calls));
        // the router's own question was asked, under the demand's kind
        $this->assertSame([DemandOffers::KIND_READ, DemandOffers::KIND_ROUTE, DemandOffers::KIND_REPLY], array_column(FakeAssistant::$calls, 'kind'));
        // nothing left the house
        Mail::assertNothingQueued();
        Mail::assertNothingSent();

        $this->actingAs($admin)->get('/admin/demands/'.$d->id)->assertOk()->assertSee('690')->assertSee('Zkopírovat text')->assertSee('Dobré, poslal bych');
        $this->actingAs($admin)->get('/admin/demands')->assertOk()->assertSee('K ohodnocení (1)');
        // the tool's page takes the link (the intake is handed over)
        $this->get($d->offer_url)->assertOk();
        $this->assertSame(Intake::STATUS_OPENED, $intake->fresh()->status);
    }

    public function test_a_size_nobody_named_gives_the_smallest_tier_as_from(): void
    {
        $this->answers(['params' => ['size_mm' => null, 'colors' => [], 'copies' => null, 'text' => null, 'place' => null, 'kind' => null, 'decor' => null, 'text2' => null, 'number' => null, 'shape' => null]]);
        FakeAssistant::$answers[DemandOffers::KIND_READ]['wish'] = 'Kdo udělá sošku psa?';
        $d = app(DemandOffers::class)->make(Demand::create(['raw' => 'Kdo udělá sošku psa?', 'status' => Demand::STATUS_NEW]));

        $this->assertSame([DemandPrice::FROM, 490.0], [$d->price['kind'], (float) $d->price['unit']]);
        $this->assertStringStartsWith('od 490', $d->priceLine());
    }

    public function test_a_reply_that_names_an_amount_it_was_not_given_is_replaced_by_the_plain_one(): void
    {
        $this->answers([], 'Dobrý den, uděláme to za 250 Kč do tří dnů.');
        $d = app(DemandOffers::class)->make(Demand::create(['raw' => 'Soška psa 15 cm', 'status' => Demand::STATUS_NEW]));

        $this->assertStringNotContainsString('250 Kč', $d->reply);
        $this->assertStringContainsString('690', $d->reply);
        $this->assertStringContainsString($d->offer_url, $d->reply);
        $this->assertStringContainsString('250', (string) $d->note);
        // the tiers and the shipping are amounts the offer knows
        $this->assertSame([], DemandOffers::foreignAmounts('Od 490 Kč, větší 990 Kč, doprava od 99 Kč.', ['unit' => 490, 'total' => 490, 'tiers' => [[100, 490], [200, 990]], 'shipping' => '99 Kč']));
        $this->assertSame(['1 200'], DemandOffers::foreignAmounts('Vyjde to na 1 200 Kč.', ['unit' => 490, 'total' => 490, 'tiers' => [], 'shipping' => null]));
    }

    public function test_a_post_that_asks_for_nothing_gets_no_offer(): void
    {
        $this->answers([], null, false);
        $d = app(DemandOffers::class)->make(Demand::create(['raw' => 'Prodám Ender 3, málo používaná.', 'status' => Demand::STATUS_NEW]));

        $this->assertSame([Demand::STATUS_SKIPPED, false, null, null], [$d->status, $d->is_demand, $d->reply, $d->intake_id]);
        $this->assertSame([DemandOffers::KIND_READ], array_column(FakeAssistant::$calls, 'kind'));
        $this->actingAs($this->admin())->get('/admin/demands?show=skipped')->assertOk()->assertSee('Prodám tiskárnu.');
    }

    public function test_no_tool_means_no_price_and_a_link_to_the_home_page(): void
    {
        $this->answers(['route' => 'human', 'tool_key' => null, 'summary' => ['cs' => 'Na tohle se podívá člověk.', 'en' => 'A person will look.', 'es' => 'Una persona.']]);
        $d = app(DemandOffers::class)->make(Demand::create(['raw' => 'Potřebuji náhradní díl do myčky.', 'status' => Demand::STATUS_NEW]));

        $this->assertSame([Demand::STATUS_OFFERED, 'human', null, DemandPrice::NONE, null], [$d->status, $d->route, $d->tool_key, $d->price['kind'], $d->intake_id]);
        $this->assertStringStartsWith(route('home'), $d->offer_url);
    }

    public function test_a_failed_call_leaves_the_demand_failed_and_again_makes_the_offer_with_the_history(): void
    {
        FakeAssistant::$fail = 'Assistant API HTTP 529';
        $d = app(DemandOffers::class)->make(Demand::create(['raw' => 'Soška psa 15 cm', 'status' => Demand::STATUS_NEW]));
        $this->assertSame(Demand::STATUS_FAILED, $d->status);
        $this->assertStringContainsString('529', $d->error);

        FakeAssistant::reset();
        $this->answers();
        $admin = $this->admin();
        $this->actingAs($admin)->post('/admin/demands/'.$d->id.'/rate', ['verdict' => 'cannot', 'verdict_note' => 'spadlo to'])->assertRedirect();
        $this->assertSame(['cannot', $admin->id], [$d->fresh()->verdict, $d->fresh()->rated_by]);
        $this->actingAs($admin)->post('/admin/demands/'.$d->id.'/again')->assertRedirect();

        $d->refresh();
        $this->assertSame([Demand::STATUS_OFFERED, 2, null], [$d->status, $d->runs, $d->verdict]);
        $this->assertSame(['failed', 'cannot', 'spadlo to'], [$d->history[0]['status'], $d->history[0]['verdict'], $d->history[0]['verdict_note']]);
        // a second "again" keeps the one intake behind the link
        $intake = $d->intake_id;
        $this->actingAs($admin)->post('/admin/demands/'.$d->id.'/again')->assertRedirect();
        $this->assertSame([$intake, 1], [$d->fresh()->intake_id, Intake::count()]);
    }

    public function test_the_verdicts_are_counted_per_tool_and_a_verdict_can_be_taken_back(): void
    {
        $this->answers();
        $admin = $this->admin();
        $d = app(DemandOffers::class)->make(Demand::create(['raw' => 'Soška psa 15 cm', 'status' => Demand::STATUS_NEW]));

        $this->actingAs($admin)->post('/admin/demands/'.$d->id.'/rate', ['verdict' => 'nonsense'])->assertSessionHasErrors('verdict');
        $this->actingAs($admin)->post('/admin/demands/'.$d->id.'/rate', ['verdict' => 'good'])->assertRedirect();
        $this->actingAs($admin)->get('/admin/demands?show=rated')->assertOk()->assertSee('100 % by šlo poslat')->assertSee('Dobré, poslal bych: 1');
        $this->actingAs($admin)->post('/admin/demands/'.$d->id.'/rate', ['verdict' => ''])->assertRedirect();
        $this->assertNull($d->fresh()->verdict);
        $this->assertNull($d->fresh()->rated_at);
    }

    public function test_the_pages_are_for_admins_only(): void
    {
        $this->get('/admin/demands')->assertRedirect();
        $this->actingAs(User::factory()->create())->get('/admin/demands')->assertRedirect();
        $this->actingAs(User::factory()->create())->post('/admin/demands', ['raw' => 'x'])->assertRedirect();
        $this->assertSame(0, Demand::count());
    }

    public function test_a_post_of_a_group_that_came_by_mail_becomes_an_offer_and_the_owner_is_mailed(): void
    {
        $this->answers();
        app(FarmSettings::class)->set('alert_email', 'owner@example.com');
        FakeMailbox::put('fb1', ['from' => 'notification@facebookmail.com', 'from_name' => 'Facebook', 'subject' => 'Jana Nováková přidala příspěvek ve skupině 3D tisk CZ/SK',
            'text' => "Jana Nováková přidala příspěvek.\nHledám někoho, kdo by udělal sošku našeho psa podle fotky, asi 15 cm.\nZobrazit na Facebooku https://www.facebook.com/groups/1/posts/2"]);
        // a request to join, a mail too old and a person's mail are not demands
        FakeMailbox::put('fb2', ['from' => 'groupupdates@facebookmail.com', 'subject' => 'Ana Amaral žádá o zapojení ve skupině Matplace']);
        FakeMailbox::put('fb3', ['from' => 'notification@facebookmail.com', 'subject' => 'Starý příspěvek ve skupině', 'date' => now()->subDays(3)->toRfc2822String()]);
        FakeMailbox::put('h1', ['from' => 'katerina@example.com', 'subject' => 'Dotaz', 'text' => 'Dobrý den, mám dotaz.']);
        FakeAssistant::$answers['email'] = ['subject' => 'Re: Dotaz', 'body' => 'Dobrý den.'];

        $this->artisan('matplace:watch-inbox')->assertExitCode(0);

        $d = Demand::sole();
        $this->assertSame([Demand::SOURCE_MAIL, 'fb1', Demand::STATUS_OFFERED, 'pet', '3D tisk CZ/SK'], [$d->source, $d->source_ref, $d->status, $d->tool_key, $d->group_name]);
        $this->assertStringContainsString('Hledám někoho', $d->raw);
        $this->assertNotNull($d->alerted_at);
        Mail::assertQueued(DemandAlert::class, fn (DemandAlert $m) => $m->demandId === $d->id && $m->hasTo('owner@example.com'));
        // the post left the inbox; the request to join and the old mail stayed as they were; the person is told about as ever
        $this->assertTrue((bool) (FakeMailbox::$messages['fb1']['archived'] ?? false));
        $this->assertFalse((bool) (FakeMailbox::$messages['fb2']['archived'] ?? false));
        $this->assertFalse((bool) (FakeMailbox::$messages['fb3']['archived'] ?? false));
        Mail::assertQueued(NewMailAlert::class, fn (NewMailAlert $m) => count($m->messages) === 1 && $m->messages[0]['id'] === 'h1');

        // the alert renders with the offer and the reply
        $html = (new DemandAlert($d->id))->render();
        $this->assertStringContainsString('690', $html);
        $this->assertStringContainsString('admin/demands/'.$d->id, $html);
        $this->assertStringStartsWith('[farm] Poptávka:', (new DemandAlert($d->id))->envelope()->subject);

        // a second pass makes nothing twice
        $this->artisan('matplace:watch-inbox')->assertExitCode(0);
        $this->assertSame(1, Demand::count());
        Mail::assertQueuedCount(2);
    }

    public function test_the_switch_off_leaves_the_mails_to_the_watch_as_before(): void
    {
        config(['watch.demands.enabled' => false]);
        FakeMailbox::put('fb1', ['from' => 'notification@facebookmail.com', 'subject' => 'Jana přidala příspěvek ve skupině', 'text' => 'Hledám tisk.']);

        $this->artisan('matplace:watch-inbox')->assertExitCode(0);

        $this->assertSame(0, Demand::count());
        $this->assertSame([], FakeAssistant::$calls);
        $this->assertFalse((bool) (FakeMailbox::$messages['fb1']['archived'] ?? false));
    }
}
