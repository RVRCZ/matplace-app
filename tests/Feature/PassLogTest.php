<?php

namespace Tests\Feature;

use App\Domain\Generation\PassLog;
use App\Domain\Generation\Refusals;
use App\Engines\Ai\FakeAssistant;
use App\Engines\Generator\FakeGenerator;
use App\Http\Controllers\Api\GenerationController;
use App\Models\Event;
use App\Models\GenerationPass;
use App\Models\GenerationRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The texts of every pass through the model tools (App\Domain\Generation\PassLog, `generation_passes`, docs/X.md §11):
 * a row for every attempt at /api/generate – refused, accepted, the admin's own – and for what follows it, with the typed
 * texts, the reader's answer, the check's raw words and what the customer was told; no photo, no IP address, no e-mail;
 * 90 days; the admin page. The generator, the assistant and the photo check are fakes: nothing is paid for.
 */
class PassLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 50, 'ai.clean_photo' => 'always']);
        Storage::fake('models');
        Storage::fake('local');
        FakeGenerator::$restyled = [];
        FakeAssistant::reset();
        $this->check(true);
    }

    /** What the faked photo check answers from now on. */
    private function check(bool $ok, string $reason = '', string $subject = 'person'): void
    {
        // a second Http::fake would stand behind the first one: the client starts anew
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => $ok, 'subject' => $subject, 'reason' => $reason])]]])]);
    }

    private function send(array $fields)
    {
        return $this->post('/api/generate', ['image' => UploadedFile::fake()->image('photo.jpg', 600, 800), 'consent' => 1] + $fields, ['Accept' => 'application/json', 'REMOTE_ADDR' => '203.0.113.77']);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);

        return $admin;
    }

    public function test_a_refused_photo_leaves_a_row_with_the_reason_the_texts_and_the_message_and_one_warning_line(): void
    {
        $this->check(false, 'cropped');
        Log::spy();
        $this->send(['kind' => 'figure', 'tool' => 'trophy', 'pedestal_name' => 'Roman', 'pedestal_dedication' => 'Mistr světa 2026', 'style' => 'lowpoly', 'target_mm' => 150])->assertStatus(422);

        $this->assertSame(1, GenerationPass::count());
        $p = GenerationPass::firstOrFail();
        $this->assertSame(['trophy', 'figure', 'request', 'refused', 422, 'photo_rejected', 'cropped', 'cropped'], [$p->page, $p->kind, $p->step, $p->outcome, $p->http_status, $p->error, $p->reason_code, $p->reason_text]);
        $this->assertSame(__('refusal.trophy.cropped'), $p->message);
        $this->assertSame(['Roman', 'Mistr světa 2026'], [$p->pedestal_name, $p->pedestal_dedication]);
        $this->assertSame('lowpoly', $p->options['style']);
        $this->assertSame(['ok' => false, 'subject' => 'person', 'reason' => 'cropped'], $p->options['checks']['front']);
        $this->assertArrayHasKey('check_ms', $p->timings);
        $this->assertNotNull($p->anonymous_session_id);
        $this->assertFalse($p->is_admin);
        $this->assertNull($p->generation_token);
        $this->assertSame(0, GenerationRequest::count());
        // nothing of the photo, the address or an e-mail is in the row
        $this->assertStringNotContainsString('203.0.113.77', json_encode($p->getAttributes()));
        $this->assertStringNotContainsString('photo.jpg', json_encode($p->getAttributes()));
        $this->assertFalse(Schema::hasColumn('generation_passes', 'ip'));
        $this->assertFalse(Schema::hasColumn('generation_passes', 'email'));
        // production's log starts at warning: one line with the code and the page
        Log::shouldHaveReceived('warning')->withArgs(fn ($line) => is_string($line) && str_starts_with($line, 'generation refused: photo_rejected/cropped on trophy'))->once();
    }

    public function test_a_free_sentence_of_the_check_is_kept_raw_beside_its_code(): void
    {
        $this->check(false, 'No clear single subject is visible in this photo', 'other');
        $this->send(['kind' => 'bust'])->assertStatus(422);
        $p = GenerationPass::firstOrFail();
        $this->assertSame(['bust', 'refused', 'unclear', 'No clear single subject is visible in this photo'], [$p->page, $p->outcome, $p->reason_code, $p->reason_text]);
    }

    public function test_a_refused_wish_keeps_the_words_as_typed_the_readers_answer_and_its_sentence(): void
    {
        FakeAssistant::$answers['wish'] = ['ok' => false, 'instruction' => '', 'reason' => 'Obličej jiné osoby udělat neumíme, napište třeba výraz nebo účes.'];
        $r = $this->send(['kind' => 'bust', 'wish' => 'udělej mi obličej Brada Pitta'])->assertStatus(422)->assertJsonPath('error', 'wish_rejected')->assertJsonPath('code', 'wish')
            ->assertJsonPath('message', 'Obličej jiné osoby udělat neumíme, napište třeba výraz nebo účes.')->assertJsonPath('advice', __('refusal.any.wish_keep'));
        $this->assertSame('Tohle přání neumíme splnit', $r->json('title'));
        $p = GenerationPass::firstOrFail();
        $this->assertSame(['bust', 'refused', 'wish_rejected', 'wish'], [$p->page, $p->outcome, $p->error, $p->reason_code]);
        $this->assertSame('udělej mi obličej Brada Pitta', $p->wish);
        $this->assertSame(['ok' => false, 'instruction' => '', 'reason' => 'Obličej jiné osoby udělat neumíme, napište třeba výraz nebo účes.'], $p->understood);
        $this->assertStringStartsWith('Obličej jiné osoby udělat neumíme', $p->message);
        $this->assertStringEndsWith(__('refusal.any.wish_keep'), $p->message);
        $this->assertArrayHasKey('wish_ms', $p->timings);
    }

    public function test_a_refused_wish_without_a_sentence_gets_the_pages_own(): void
    {
        FakeAssistant::$answers['wish'] = ['ok' => false, 'instruction' => '', 'reason' => ''];
        $this->send(['kind' => 'pet', 'wish' => 'xx'])->assertStatus(422)->assertJsonPath('message', __('refusal.pet.wish'));
    }

    public function test_an_accepted_attempt_and_its_result_are_two_rows_of_the_same_generation(): void
    {
        FakeAssistant::$answers['wish'] = ['ok' => true, 'instruction' => 'Remove the glasses.', 'reason' => ''];
        $this->send(['kind' => 'pet', 'wish' => 'bez brýlí', 'pedestal_name' => 'Sára'])->assertCreated();
        $g = GenerationRequest::latest('id')->firstOrFail();

        $first = GenerationPass::where('step', 'request')->firstOrFail();
        $this->assertSame(['pet', 'accepted', 201, $g->token, 'bez brýlí', 'Sára'], [$first->page, $first->outcome, $first->http_status, $first->generation_token, $first->wish, $first->pedestal_name]);
        $this->assertSame('Remove the glasses.', $first->understood['instruction']);

        // the queue is sync in the suite: the model is done, and its end is a row too
        $result = GenerationPass::where('step', 'result')->firstOrFail();
        $this->assertSame(['pet', 'finished', $g->token, 'bez brýlí'], [$result->page, $result->outcome, $result->generation_token, $result->wish]);
        $this->assertSame('Remove the glasses.', $result->understood['instruction']);
        $this->assertSame('pet', $result->options['kind']);
        $this->assertNotNull($result->options['engine']);
    }

    public function test_a_failed_generation_keeps_the_engines_own_error_and_a_step_of_the_preparation_is_a_row(): void
    {
        $g = GenerationRequest::create(['token' => 'tok123456789', 'type' => 'image', 'engine' => 'tripo', 'status' => 'processing', 'progress' => 10, 'prompt' => 'figure', 'target_mm' => 120,
            'description' => ['kind' => 'figure', 'trophy' => true, 'pedestal_name' => 'Jan']]);
        $this->assertSame(0, GenerationPass::count());

        // the preparation of the photo wrote its verdict (PhotoPrep::judge): a row of the step, with who the check was and its note
        $g->update(['description' => ['prep' => ['clean' => 'gemini', 'front' => ['turn_deg' => 90.0, 'score' => 0.84, 'matched' => true], 'check' => 'extra_parts', 'check_note' => 'a second head on the back', 'retries' => 1, 'first_fault' => 'extra_parts']] + $g->description]);
        $step = GenerationPass::where('step', 'prep')->firstOrFail();
        $this->assertSame(['trophy', 'step', 'extra_parts', 'a second head on the back'], [$step->page, $step->outcome, $step->reason_code, $step->reason_text]);
        $this->assertSame(0.84, $step->prep['front']['score']);
        $this->assertSame(1, $step->prep['retries']);

        // a progress update changes nothing of it: no row
        $g->update(['progress' => 55]);
        $this->assertSame(1, GenerationPass::count());

        $g->update(['status' => 'failed', 'error' => 'Tripo HTTP 500: {"code":2010,"message":"You need more credits to start a new task. Write to billing@tripo3d.ai"}']);
        $end = GenerationPass::where('step', 'result')->firstOrFail();
        $this->assertSame(['failed', 'engine_error', 'Jan'], [$end->outcome, $end->error, $end->pedestal_name]);
        $this->assertStringContainsString('You need more credits', $end->service_error);
        $this->assertStringNotContainsString('billing@tripo3d.ai', $end->service_error);
        $this->assertSame(__('refusal.trophy.failed'), $end->message);

        // our own short code stays a code (the model did not match the photo twice)
        $h = GenerationRequest::create(['token' => 'tok000000002', 'type' => 'image', 'engine' => 'tripo', 'status' => 'processing', 'progress' => 10, 'prompt' => 'pet', 'description' => ['kind' => 'pet']]);
        $h->update(['status' => 'failed', 'error' => 'photo_unfit']);
        $unfit = GenerationPass::where('generation_token', 'tok000000002')->firstOrFail();
        $this->assertSame(['failed', 'photo_unfit', null, __('refusal.pet.unfit')], [$unfit->outcome, $unfit->error, $unfit->service_error, $unfit->message]);
    }

    /** 31 Dec 2026: a visitor whose picture the generator's content filter refused was told to try the same again, and did. */
    public function test_a_picture_the_generator_refuses_is_said_so_and_not_called_our_fault(): void
    {
        $sentence = 'Tripo task failed: The input is rejected due to violation of content policy';
        foreach ([['figure', $sentence], ['pet', 'tripo_banned']] as $i => [$kind, $error]) {
            $g = GenerationRequest::create(['token' => 'tokrefused0'.$i, 'type' => 'image', 'engine' => 'tripo', 'status' => 'processing', 'progress' => 10, 'prompt' => $kind, 'description' => ['kind' => $kind]]);
            $g->update(['status' => 'failed', 'error' => $error]);
            $end = GenerationPass::where('generation_token', $g->token)->firstOrFail();
            // the admin reads the generator's own words, the visitor what to do
            $this->assertSame(['failed', 'photo_refused', $error, __('refusal.any.refused')], [$end->outcome, $end->error, $end->service_error, $end->message]);
            $this->assertSame($error, $g->fresh()->error);
            $this->assertSame('photo_refused', GenerationController::describe($g->fresh())['error']);
        }
        $this->assertStringContainsString('vyberte prosím jinou', __('refusal.any.refused', [], 'cs'));
        $this->assertStringNotContainsString('na naší straně', __('refusal.any.refused', [], 'cs'));
        // any other trouble of the generator stays our fault and worth another try
        foreach (['Tripo HTTP 500: {"code":2010}', 'tripo_failed', 'timeout', null] as $other) {
            $this->assertSame('failed', Refusals::failureCode($other));
        }
        $this->assertSame(['unfit', 'not_prepared'], [Refusals::failureCode('photo_unfit'), Refusals::failureCode('photo_not_prepared')]);
    }

    public function test_the_admins_own_attempts_are_kept_and_marked_though_they_are_not_in_the_events(): void
    {
        $this->check(false, 'cropped');
        $this->actingAs($this->admin())->send(['kind' => 'figure', 'tool' => 'trophy'])->assertStatus(422);
        $this->assertSame(0, Event::where('type', 'photo_rejected')->count());
        $p = GenerationPass::firstOrFail();
        $this->assertTrue($p->is_admin);
        $this->assertSame('refused', $p->outcome);
    }

    public function test_a_missing_consent_a_reached_limit_and_an_unknown_description_are_rows_too(): void
    {
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'figure', 'page' => 'giant'], ['Accept' => 'application/json'])->assertStatus(422);
        $p = GenerationPass::latest('id')->firstOrFail();
        $this->assertSame(['giant', 'refused', 'validation', 'consent', __('refusal.any.consent')], [$p->page, $p->outcome, $p->error, $p->reason_code, $p->message]);
        $this->assertStringContainsString('consent', $p->reason_text);

        config(['ai.daily_limits.generate_guest' => 0]);
        $this->postJson('/api/generate', ['prompt' => 'hokejista s holí', 'tool' => 'trophy'])->assertStatus(429);
        $p = GenerationPass::latest('id')->firstOrFail();
        $this->assertSame(['trophy', 'refused', 429, 'daily_limit', 'limit', 'hokejista s holí'], [$p->page, $p->outcome, $p->http_status, $p->error, $p->reason_code, $p->prompt]);
        $this->assertStringContainsString('Dnešní limit', $p->message);

        $this->postJson('/api/generate', ['describe' => 'nonexistent1'])->assertNotFound();
        $p = GenerationPass::latest('id')->firstOrFail();
        $this->assertSame(['home', 'refused', 404, 'ModelNotFoundException'], [$p->page, $p->outcome, $p->http_status, $p->error]);
    }

    public function test_a_change_in_words_is_a_row_with_the_instruction(): void
    {
        config(['ai.daily_limits.generate_guest' => 50]);
        $this->postJson('/api/generate', ['prompt' => 'šachový kůň', 'tool' => 'trophy'])->assertCreated();
        $g = GenerationRequest::latest('id')->firstOrFail();
        $this->postJson("/api/generate/{$g->token}/refine", ['instruction' => 'přidej korunu'])->assertCreated();
        $p = GenerationPass::where('step', 'refine')->firstOrFail();
        $this->assertSame(['trophy', 'accepted', 'přidej korunu', $g->token], [$p->page, $p->outcome, $p->prompt, $p->options['source']]);
        $this->assertNotNull($p->generation_token);
    }

    public function test_writing_the_row_never_breaks_the_request(): void
    {
        Schema::drop('generation_passes');
        $this->check(false, 'cropped');
        Log::spy();
        $this->send(['kind' => 'figure'])->assertStatus(422)->assertJsonPath('code', 'cropped');
        Log::shouldHaveReceived('warning')->withArgs(fn ($line) => $line === 'Pass log: the row was not written')->atLeast()->once();
        $this->check(true);
        $this->send(['kind' => 'bust'])->assertCreated()->assertJsonPath('generation.status', 'done');
    }

    public function test_texts_are_cut_and_an_email_an_address_or_a_key_typed_into_one_is_blotted_out(): void
    {
        $this->assertSame(PassLog::MAX, mb_strlen(PassLog::text(str_repeat('ž', 5000))));
        $this->assertSame('napište mi na [e-mail], jsem na [ip]', PassLog::text('napište mi na jan.novak@example.com, jsem na 192.168.1.20'));
        $this->assertSame('GET https://x.test/v1?key=… failed', PassLog::text('GET https://x.test/v1?key=AIzaSyD-secret failed'));
        $this->assertSame(['cut'], array_keys(PassLog::structure(['a' => array_fill(0, 30, str_repeat('x', 1500))])));

        $pass = PassLog::record(['page' => 'pet', 'step' => 'request', 'outcome' => 'accepted', 'wish' => str_repeat('a', 3000).' jan@example.com', 'pedestal_name' => str_repeat('ř', 300),
            'error' => str_repeat('e', 90), 'reason_code' => str_repeat('c', 90), 'understood' => ['reason' => 'pište na jan@example.com']]);
        $this->assertNotNull($pass);
        $this->assertSame([PassLog::MAX, 100, 40, 64], [mb_strlen($pass->wish), mb_strlen($pass->pedestal_name), strlen($pass->error), strlen($pass->reason_code)]);
        $this->assertSame('pište na [e-mail]', $pass->understood['reason']);
    }

    public function test_rows_are_deleted_after_ninety_days_by_the_nightly_prune(): void
    {
        $old = PassLog::record(['page' => 'pet', 'step' => 'request', 'outcome' => 'refused']);
        $old->forceFill(['created_at' => now()->subDays(GenerationPass::KEEP_DAYS + 1)])->save();
        $kept = PassLog::record(['page' => 'pet', 'step' => 'request', 'outcome' => 'refused']);
        $kept->forceFill(['created_at' => now()->subDays(GenerationPass::KEEP_DAYS - 1)])->save();

        $this->artisan('matplace:prune --dry-run')->expectsOutputToContain('tool pass texts removed: 1')->assertSuccessful();
        $this->assertSame(2, GenerationPass::count());
        $this->artisan('matplace:prune')->expectsOutputToContain('tool pass texts removed: 1')->assertSuccessful();
        $this->assertSame([$kept->id], GenerationPass::pluck('id')->all());
        $this->assertSame(90, GenerationPass::KEEP_DAYS);
        foreach (['cs', 'en', 'es'] as $locale) {
            $lines = collect((array) trans('privacy.sections', [], $locale))->pluck('li')->flatten()->implode("\n");
            $this->assertStringContainsString('90', $lines, "the privacy page in {$locale} says how long the texts are kept");
        }
    }

    public function test_the_admin_page_lists_the_passes_newest_first_with_filters_and_the_full_texts(): void
    {
        $guest = PassLog::record(['page' => 'trophy', 'kind' => 'figure', 'step' => 'request', 'outcome' => 'refused', 'error' => 'photo_rejected', 'reason_code' => 'cropped', 'reason_text' => 'cropped',
            'message' => 'Na fotce není celá postava.', 'pedestal_name' => 'Roman Vítěz', 'http_status' => 422, 'anonymous_session_id' => 7]);
        $mine = PassLog::record(['page' => 'pet', 'kind' => 'pet', 'step' => 'request', 'outcome' => 'accepted', 'wish' => 'uši nahoru prosím', 'understood' => ['ok' => true, 'instruction' => 'Ears up.'],
            'is_admin' => true, 'generation_token' => 'abc123def456', 'http_status' => 201]);

        $this->get('/admin/farm/passes')->assertRedirect();
        $this->assertNotSame(200, $this->actingAs(User::factory()->create())->get('/admin/farm/passes')->status());

        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/farm/passes')->assertOk()
            ->assertSeeInOrder(['uši nahoru prosím', 'Roman Vítěz'])
            ->assertSee('photo_rejected / cropped')->assertSee('Na fotce není celá postava.')->assertSee('Ears up.')->assertSee('Průchody nástroji');
        $this->actingAs($admin)->get('/admin/farm/passes?page_key=trophy')->assertOk()->assertSee('Roman Vítěz')->assertDontSee('uši nahoru prosím');
        $this->actingAs($admin)->get('/admin/farm/passes?outcome=accepted')->assertOk()->assertSee('uši nahoru prosím')->assertDontSee('Roman Vítěz');
        $this->actingAs($admin)->get('/admin/farm/passes?who=admin')->assertOk()->assertSee('uši nahoru prosím')->assertDontSee('Roman Vítěz');
        $this->actingAs($admin)->get('/admin/farm/passes?who=customers')->assertOk()->assertSee('Roman Vítěz')->assertDontSee('uši nahoru prosím');
        $this->actingAs($admin)->get('/admin/farm/passes?generation=abc123def456')->assertOk()->assertSee('uši nahoru prosím')->assertDontSee('Roman Vítěz');
        $this->actingAs($admin)->get('/admin/farm/passes?session=7')->assertOk()->assertSee('Roman Vítěz')->assertDontSee('uši nahoru prosím');
        // the link stands beside the activity stream and the exits
        $this->actingAs($admin)->get('/admin/farm/exits')->assertOk()->assertSee(route('admin.farm.passes'), false);
        $this->assertNotNull($guest);
        $this->assertNotNull($mine);
    }
}
