<?php

namespace Tests\Feature;

use App\Domain\Generation\KeptPhotos;
use App\Engines\Ai\FakeAssistant;
use App\Engines\Generator\FakeGenerator;
use App\Models\GenerationPass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The customer's own front photo, kept a short time for the admin (App\Domain\Generation\KeptPhotos; Roman, 14 Dec 2026:
 * a refused "Rex" and deformed statues nobody could look into). Kept for every outcome, shown only to the admin on the
 * passes page, deleted by matplace:prune after AI_PHOTO_KEEP_DAYS days; 0 keeps nothing. The texts say so.
 */
class KeptPhotosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 50, 'ai.clean_photo' => 'always',
            'ai.photo_prep.enabled' => false, 'ai.photo_keep_days' => 14]);
        Storage::fake('models');
        Storage::fake('local');
        FakeGenerator::$restyled = [];
        FakeAssistant::reset();
        $this->check(true);
    }

    private function check(bool $ok, string $reason = '', string $subject = 'pet'): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => $ok, 'subject' => $subject, 'reason' => $reason])]]])]);
    }

    private function send(string $kind = 'pet')
    {
        return $this->post('/api/generate', ['image' => UploadedFile::fake()->image('rex.jpg', 600, 800), 'consent' => 1, 'kind' => $kind], ['Accept' => 'application/json']);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);

        return $admin;
    }

    private static function kept(): array
    {
        return Storage::disk('local')->files(KeptPhotos::DIR);
    }

    public function test_the_front_photo_is_kept_when_it_is_made_into_a_statue_and_when_it_is_refused(): void
    {
        $this->send()->assertCreated();
        $this->check(false, 'no_animal', 'person');
        $this->send()->assertStatus(422);

        $this->assertCount(2, self::kept());
        $passes = GenerationPass::where('step', 'request')->orderBy('id')->get();
        $this->assertSame(['accepted', 'refused'], $passes->pluck('outcome')->all());
        foreach ($passes as $p) {
            $name = $p->options['kept_photo'] ?? null;
            $this->assertMatchesRegularExpression(KeptPhotos::NAME, (string) $name);
            $this->assertNotNull(KeptPhotos::path($name));
            $this->assertNotFalse(@getimagesize((string) KeptPhotos::path($name)), 'the photo itself, as it came');
        }
        // the working copy of the refused photo is still deleted at once; only the kept copy stays
        $this->assertSame([], Storage::disk('local')->allFiles('photos'));
    }

    public function test_the_admin_sees_the_photo_on_the_passes_page_and_nobody_else_gets_it(): void
    {
        $this->check(false, 'no_animal', 'person');
        $this->send()->assertStatus(422);
        $name = GenerationPass::firstOrFail()->options['kept_photo'];
        $url = route('admin.farm.passes.photo', $name);

        $this->get($url)->assertRedirect();   // a guest is sent to sign in
        $this->assertContains($this->actingAs(User::factory()->create())->get($url)->status(), [302, 403], 'a customer does not get it');

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.farm.passes'))->assertOk()->assertSee($url, false)->assertSee('Fotka, jak ji poslal');
        $this->actingAs($admin)->get(route('admin.farm.passes', ['photos' => 1]))->assertOk()->assertSee($url, false);
        $res = $this->actingAs($admin)->get($url)->assertOk();
        $this->assertStringStartsWith('image/', (string) $res->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->actingAs($admin)->get(route('admin.farm.passes.photo', '20261214-aaaaaaaaaaaaaaaaaaaa.jpg'))->assertNotFound();

        // a kept file that is not a picture is never served
        Storage::disk('local')->put(KeptPhotos::DIR.'/20261214-bbbbbbbbbbbbbbbbbbbb.png', '<script>alert(1)</script>');
        $this->actingAs($admin)->get(route('admin.farm.passes.photo', '20261214-bbbbbbbbbbbbbbbbbbbb.png'))->assertNotFound();
    }

    public function test_the_prune_deletes_kept_photos_after_the_days_and_all_of_them_when_switched_off(): void
    {
        $this->send()->assertCreated();
        $this->send()->assertCreated();
        [$old, $new] = self::kept();
        touch(Storage::disk('local')->path($old), time() - 15 * 86400);
        Artisan::call('matplace:prune');
        $this->assertSame([$new], self::kept());

        config(['ai.photo_keep_days' => 0]);
        $this->send()->assertCreated();
        $this->assertSame([$new], self::kept(), 'switched off: nothing new is kept');
        $this->assertArrayNotHasKey('kept_photo', (array) GenerationPass::where('step', 'request')->latest('id')->firstOrFail()->options);
        Artisan::call('matplace:prune');
        $this->assertSame([], self::kept(), 'switched off: what was kept goes too');
    }

    public function test_a_bust_keeps_its_photo_too(): void
    {
        $this->check(true, '', 'person');
        $this->send('bust')->assertCreated();
        $this->assertCount(1, self::kept());
    }

    public function test_the_texts_no_longer_promise_deletion_within_a_day_and_say_fourteen_days(): void
    {
        foreach (['cs' => ['24 hodin', '14 dní', 'smazali'], 'en' => ['24 hours', '14 days', 'removed it'], 'es' => ['24 horas', '14 días', 'hemos borrado']] as $locale => [$day, $fortnight, $deleted]) {
            foreach (['pet.privacy', 'pet.privacy.owner', 'figure.privacy', 'maty.guide.consent'] as $key) {
                $text = Lang::get($key, [], $locale);
                $this->assertStringNotContainsString($day, $text, $locale.' '.$key);
                $this->assertStringContainsString($fortnight, $text, $locale.' '.$key);
            }
            foreach (['figure.consent', 'pet.consent', 'pet.consent.owner'] as $key) {
                $this->assertStringContainsString($fortnight, Lang::get($key, [], $locale), $locale.' '.$key);
            }
            foreach (['no_person', 'several_people', 'cropped'] as $why) {
                $this->assertStringNotContainsString($deleted, Lang::get('pet.rejected.owner.'.$why, [], $locale), $locale.' '.$why);
            }
        }
        $this->get('/privacy')->assertOk()->assertSee('nejdéle 14 dní (i odmítnutou)', false)->assertDontSee('Samotnou fotku k nim neukládáme', false);
        $this->get('/en/privacy')->assertOk()->assertSee('at most 14 days (a refused one too)', false);
    }
}
