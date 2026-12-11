<?php

namespace Tests\Feature;

use App\Console\Commands\MatyPrune;
use App\Domain\Farm\FarmSettings;
use App\Domain\Maty\Maty;
use App\Domain\Maty\MatyNumbers;
use App\Domain\Stats\CampaignFunnel;
use App\Engines\Ai\FakeAssistant;
use App\Mail\PlainMessage;
use App\Models\AnonymousSession;
use App\Models\Event;
use App\Models\FarmOrder;
use App\Models\GenerationRequest;
use App\Models\MatyDigest;
use App\Models\MatyMessage;
use App\Models\MatyTalk;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Maty for the staff (docs/AN.md §30.5–30.6): the page /admin/farm/maty with her numbers, talks and the day's limit, her
 * block in the campaigns' funnel, the weekly digest (kept, shown, mailed; no model under ten talks), the deletion of talks
 * after 90 days, and what the privacy text says about her.
 */
class MatyAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        FakeAssistant::reset();
        config(['features.maty' => true, 'farm.settings.admin_email' => 'farm@example.com']);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);

        return $admin;
    }

    private function browser(): AnonymousSession
    {
        return AnonymousSession::create(['token' => Str::random(40), 'ip' => '10.0.0.'.random_int(1, 250), 'user_agent' => 'test', 'last_seen_at' => now()]);
    }

    /** @param  list<array{0: string, 1: string}>  $lines  role, text */
    private function talk(array $lines = [['user', 'Kolik to stojí?'], ['maty', 'Soška 10 cm stojí 690 Kč.']], array $over = []): MatyTalk
    {
        $talk = MatyTalk::create($over + ['token' => Str::random(32), 'anonymous_session_id' => $this->browser()->id, 'locale' => 'cs', 'page' => 'pet', 'source' => 'facebook',
            'messages' => count(array_filter($lines, fn ($l) => $l[0] === 'user')), 'cost_czk' => 0.5]);
        foreach ($lines as [$role, $text]) {
            $talk->lines()->create(['role' => $role, 'text' => $text, 'model' => $role === 'maty' ? 'claude-opus-5-5' : null, 'tokens_in' => 900, 'tokens_out' => 40, 'tokens_cached' => 800, 'ms' => 1200,
                'signal_kind' => $role === 'maty' ? 'price' : null, 'signal_note' => $role === 'maty' ? 'asks about the price with delivery' : null]);
        }

        return $talk;
    }

    public function test_the_page_shows_the_numbers_the_talks_and_one_talk(): void
    {
        $talk = $this->talk();
        $staff = $this->talk([['user', 'náš test']], ['staff' => true]);
        foreach (['maty_seen', 'maty_seen', 'maty_seen', 'maty_open'] as $type) {
            Event::create(['session_id' => $talk->anonymous_session_id, 'locale' => 'cs', 'type' => $type, 'meta' => ['tool' => 'pet', 'code' => 'tap']]);
        }
        Event::create(['session_id' => $talk->anonymous_session_id, 'locale' => 'cs', 'type' => 'maty_guide', 'meta' => ['tool' => 'pet', 'step' => 'photo']]);
        Event::create(['session_id' => $talk->anonymous_session_id, 'locale' => 'cs', 'type' => 'photo_recheck', 'meta' => ['code' => 'passed', 'from' => 'no_animal', 'to' => 'ok']]);
        // the visitor of the talk sent a photo and has a figurine; an order of his is paid
        GenerationRequest::create(['token' => 'g'.uniqid(), 'type' => 'image', 'status' => 'done', 'anonymous_session_id' => $talk->anonymous_session_id, 'description' => ['kind' => 'pet']]);
        FarmOrder::factory()->create(['anonymous_session_id' => $talk->anonymous_session_id, 'paid_at' => now(), 'status' => FarmOrder::STATUS_QUEUED]);

        $n = app(MatyNumbers::class)->compute(now()->subDays(7));
        $this->assertSame([3, 1, 1, 1], [$n['seen'], $n['opened'], $n['talks'], $n['messages']]);
        $this->assertSame(['photo' => 1, 'model' => 1, 'order' => 1, 'paid' => 1], $n['reached']);
        $this->assertSame(['passed' => 1, 'refused' => 0], $n['recheck']);
        $this->assertSame(['price' => 1], $n['signals']);
        $this->assertSame(['photo' => 1], $n['guide']);

        $this->get(route('admin.farm.maty'))->assertRedirect();
        // somebody who is not staff is sent away
        $this->actingAs(User::factory()->create())->get(route('admin.farm.maty'))->assertRedirect();
        $page = $this->actingAs($this->admin())->get(route('admin.farm.maty'))->assertOk()
            ->assertSeeInOrder(['Bublina ukázána', 'Panel otevřen', 'Rozhovory', 'Kam došli ti, kdo s Maty mluvili', 'Zaplatili', 'Druhé posouzení odmítnuté fotky', 'Útrata', 'Týdenní přehledy'])
            ->assertSee(route('admin.farm.maty.talk', $talk), false)->assertDontSee(route('admin.farm.maty.talk', $staff), false);
        // our own talks only when asked for
        $this->get(route('admin.farm.maty', ['staff' => 1]))->assertOk()->assertSee(route('admin.farm.maty.talk', $staff), false);
        $page->assertSee('Maty</a>', false);
        // the models' names come from the settings (they were empty once: a wrong key), and no directive is left in the text
        $this->assertNotEmpty(config('ai.anthropic.kind_models.maty'));
        $page->assertSee((string) config('ai.anthropic.kind_models.maty'))->assertDontSee('@else')->assertDontSee('@endif');
        // the list says what a talk began with and which signals it holds
        $page->assertSee('První zpráva a signály');

        $this->get(route('admin.farm.maty.talk', $talk))->assertOk()->assertSeeInOrder(['Kolik to stojí?', 'Soška 10 cm stojí 690 Kč.', 'Signál: cena', 'asks about the price with delivery', 'z mezipaměti 800']);
    }

    public function test_the_days_limit_is_changed_on_the_page(): void
    {
        $this->actingAs($this->admin())->post(route('admin.farm.maty.budget'), ['maty_daily_usd' => '7.5'])->assertRedirect();
        $this->assertSame(7.5, (float) app(FarmSettings::class)->get('maty_daily_usd'));
        $this->post(route('admin.farm.maty.budget'), ['maty_daily_usd' => '-1'])->assertSessionHasErrors('maty_daily_usd');
        $this->actingAs(User::factory()->create())->post(route('admin.farm.maty.budget'), ['maty_daily_usd' => '50'])->assertRedirect();
        $this->assertSame(7.5, (float) app(FarmSettings::class)->get('maty_daily_usd'));
    }

    public function test_the_campaigns_funnel_has_her_block(): void
    {
        $session = $this->browser();
        $utm = ['utm_source' => 'facebook', 'utm_medium' => 'cpc', 'utm_campaign' => 'soska-pejska', 'utm_content' => 'video1'];
        foreach ([Event::PAGE, 'maty_seen', 'maty_open', 'maty_msg', 'maty_action', 'photo_recheck'] as $type) {
            Event::create(['session_id' => $session->id, 'locale' => 'cs', 'type' => $type, 'source' => 'facebook', 'utm' => $utm]);
        }
        $other = $this->browser();
        Event::create(['session_id' => $other->id, 'locale' => 'cs', 'type' => Event::PAGE, 'source' => 'facebook', 'utm' => $utm]);
        Event::create(['session_id' => $other->id, 'locale' => 'cs', 'type' => 'maty_seen', 'source' => 'facebook', 'utm' => $utm]);

        $total = app(CampaignFunnel::class)->compute(7)['total'];
        $this->assertSame(['maty_seen' => 2, 'maty_open' => 1, 'maty_msg' => 1, 'maty_action' => 1, 'photo_recheck' => 1], $total['maty']);
        $this->actingAs($this->admin())->get(route('admin.stats.campaigns'))->assertOk()->assertSee('data-campaign-maty', false)->assertSeeInOrder(['Maty, poradkyně', 'Otevřel Maty', 'Druhé posouzení fotky']);
    }

    public function test_under_ten_talks_the_digest_calls_no_model(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->talk();
        }
        // our own talks do not count
        $this->talk([['user', 'test']], ['staff' => true]);
        $this->artisan('matplace:maty-digest')->expectsOutputToContain('Málo rozhovorů')->assertSuccessful();
        $digest = MatyDigest::firstOrFail();
        $this->assertSame([MatyDigest::STATUS_FEW, 9], [$digest->status, $digest->talks]);
        $this->assertSame([], FakeAssistant::$calls);
        Mail::assertNothingSent();
        $this->actingAs($this->admin())->get(route('admin.farm.maty'))->assertOk()->assertSee('málo rozhovorů, model se nevolal');
    }

    public function test_the_digest_is_written_kept_shown_and_mailed(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->talk([['user', 'Posíláte i na Slovensko? Můj mail je jana@example.com, tel. +420 601 234 567'], ['maty', 'Ano, na Slovensko posíláme.'], ['event', 'leave_question']]);
        }
        $this->talk([['user', 'tajný náš test']], ['staff' => true]);
        FakeAssistant::$answers[Maty::KIND_DIGEST] = [
            'findings' => [
                ['title' => 'Malé zjištění', 'evidence' => 'Dva rozhovory.', 'proposal' => 'Upravit větu.', 'affects' => 2, 'size' => 'S'],
                ['title' => 'Lidé se ptají na Slovensko', 'evidence' => 'Deset rozhovorů: „Posíláte i na Slovensko?“', 'proposal' => 'Napsat cenu dopravy na Slovensko pod cenu sošky.', 'affects' => 10, 'size' => 'M'],
                ['title' => 'Bez velikosti', 'evidence' => 'x', 'proposal' => 'y', 'affects' => 5, 'size' => 'XXL'],
            ],
            'missed' => [['what' => 'Nevěděla cenu dopravy na Slovensko.', 'example' => 'Kolik stojí doprava do Bratislavy?']],
        ];
        $this->artisan('matplace:maty-digest', ['--since' => now()->subDays(3)->toDateString()])->expectsOutputToContain('10 talks read, 3 findings')->assertSuccessful();

        $digest = MatyDigest::firstOrFail();
        $this->assertSame(MatyDigest::STATUS_DONE, $digest->status);
        // the findings that touch the most visitors first; a size outside the scale becomes the middle one
        $this->assertSame([['Lidé se ptají na Slovensko', 10, 'M'], ['Bez velikosti', 5, 'M'], ['Malé zjištění', 2, 'S']], array_map(fn (array $f) => [$f['title'], $f['affects'], $f['size']], $digest->findings));
        $this->assertSame('Nevěděla cenu dopravy na Slovensko.', $digest->missed[0]['what']);
        $this->assertSame(10, $digest->numbers['talks']);
        $this->assertNotNull($digest->mailed_at);

        // one call of the digest's kind; the model reads the talks without anything that names a visitor, and never our own
        $this->assertCount(1, FakeAssistant::$calls);
        $call = FakeAssistant::$calls[0];
        $this->assertSame(Maty::KIND_DIGEST, $call['kind']);
        $this->assertStringContainsString('VISITOR: Posíláte i na Slovensko?', $call['user']);
        $this->assertStringContainsString('PRESSED: leave_question', $call['user']);
        $this->assertStringContainsString('NUMBERS OF THE PERIOD', $call['user']);
        $this->assertStringNotContainsString('jana@example.com', $call['user']);
        $this->assertStringNotContainsString('601 234 567', $call['user']);
        $this->assertStringNotContainsString('tajný náš test', $call['user']);

        Mail::assertSent(PlainMessage::class, fn (PlainMessage $m) => $m->hasTo('farm@example.com') && str_contains($m->text, 'Lidé se ptají na Slovensko') && str_contains($m->text, 'Co Maty nevěděla nebo řekla špatně'));
        $this->actingAs($this->admin())->get(route('admin.farm.maty'))->assertOk()
            ->assertSeeInOrder(['Lidé se ptají na Slovensko', 'týká se 10 rozhovorů', 'Napsat cenu dopravy na Slovensko pod cenu sošky.', 'Co Maty nevěděla nebo řekla špatně', 'Nevěděla cenu dopravy na Slovensko.']);

        // --no-mail keeps it without sending; a failure of the model is kept as a failure
        Mail::fake();
        $this->artisan('matplace:maty-digest', ['--no-mail' => true])->assertSuccessful();
        Mail::assertNothingSent();
        FakeAssistant::$fail = 'overloaded';
        $this->artisan('matplace:maty-digest')->assertFailed();
        $this->assertSame(MatyDigest::STATUS_FAILED, MatyDigest::latest('id')->firstOrFail()->status);
    }

    public function test_the_digest_and_the_deletion_are_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())->mapWithKeys(fn ($e) => [Str::after($e->command, 'artisan" ') => $e->expression]);
        $digest = $events->first(fn ($expr, $command) => str_contains($command, 'matplace:maty-digest'));
        $this->assertSame('0 6 * * 1', $digest);
        $this->assertNotNull($events->first(fn ($expr, $command) => str_contains($command, 'matplace:maty-prune')));
    }

    public function test_talks_older_than_ninety_days_are_deleted_with_their_lines(): void
    {
        $old = $this->talk();
        $old->forceFill(['created_at' => now()->subDays(MatyPrune::DAYS + 1)])->save();
        $fresh = $this->talk();
        $fresh->forceFill(['created_at' => now()->subDays(MatyPrune::DAYS - 1)])->save();
        $this->artisan('matplace:maty-prune')->expectsOutputToContain('Deleted 1 talks')->assertSuccessful();
        $this->assertNull(MatyTalk::find($old->id));
        $this->assertSame(0, MatyMessage::where('maty_talk_id', $old->id)->count());
        $this->assertNotNull(MatyTalk::find($fresh->id));
        $this->assertSame(2, MatyMessage::where('maty_talk_id', $fresh->id)->count());
    }

    public function test_the_privacy_text_names_the_talk_in_three_languages(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('Rozhovor s poradkyní Maty')->assertSee('Rozhovory s poradkyní Maty – 90 dní')->assertSee('odpovědi poradkyně Maty');
        $this->get('/en/privacy')->assertOk()->assertSee('The talk with Maty, the assistant')->assertSee('Talks with Maty, the assistant – 90 days');
        $this->get('/es/privacy')->assertOk()->assertSee('La conversación con Maty, la asistente')->assertSee('Conversaciones con Maty, la asistente – 90 días');
    }
}
