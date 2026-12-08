<?php

namespace Tests\Feature;

use App\Domain\Generation\Refusals;
use App\Models\GenerationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A refused model says why and what to do next in the words of the page that asked (App\Domain\Generation\Refusals,
 * docs/X.md §11; the owner, 5 Dec 2026: "choose Bust" makes no sense on the trophy page). These tests fail when a reason
 * of the photo check, a page that asks for a model, or a language is added without its sentence. The photo check is
 * Http::fake; nothing is paid for.
 */
class RefusalMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const LOCALES = ['cs', 'en', 'es'];

    private function lines(string $locale): array
    {
        return (array) json_decode((string) file_get_contents(base_path("lang/{$locale}.json")), true);
    }

    public function test_every_reason_the_check_can_give_on_a_page_has_that_pages_own_sentence_in_every_language(): void
    {
        $this->assertSame(Refusals::PAGES, array_keys(Refusals::ON_PAGE), 'every page lists what the photo check can answer there');
        foreach (self::LOCALES as $locale) {
            $lines = $this->lines($locale);
            foreach (Refusals::ON_PAGE as $page => $codes) {
                foreach ($codes as $code) {
                    $this->assertContains($code, Refusals::PHOTO);
                    $this->assertNotSame('', trim((string) ($lines["refusal.{$page}.{$code}"] ?? '')), "refusal.{$page}.{$code} is missing in {$locale}");
                }
            }
        }
    }

    public function test_no_page_and_no_code_falls_through_to_an_empty_or_raw_message(): void
    {
        foreach (self::LOCALES as $locale) {
            app()->setLocale($locale);
            foreach (Refusals::PAGES as $page) {
                foreach (Refusals::codes() as $code) {
                    $text = Refusals::message($page, $code, ['n' => 1, 'm' => 3, 'price' => '9 Kč', 'missing' => '4 Kč']);
                    $this->assertGreaterThan(20, mb_strlen($text), "{$page}/{$code} in {$locale}");
                    $this->assertStringStartsNotWith('refusal.', $text, "{$page}/{$code} in {$locale} is a bare key");
                    $this->assertDoesNotMatchRegularExpression('/:(n|m|price|missing|max|mb)\b/', $text, "{$page}/{$code} in {$locale} keeps a placeholder");
                    $this->assertNotSame('', Refusals::title($code));
                    $this->assertStringStartsNotWith('refusal.', Refusals::title($code));
                }
                // what the page's script gets: every code and every title
                $forPage = Refusals::forPage($page);
                $this->assertSame(Refusals::codes(), array_keys($forPage['messages']));
                $this->assertSame(array_keys(Refusals::TITLES), array_keys($forPage['titles']));
            }
        }
        // every code has a title group of its own
        $grouped = array_merge(...array_values(Refusals::TITLES));
        $this->assertEqualsCanonicalizing(Refusals::codes(), $grouped);
    }

    public function test_the_advice_fits_the_page(): void
    {
        app()->setLocale('cs');
        $this->assertStringContainsString('Bustu', Refusals::message('figure', 'cropped'));
        foreach (['trophy', 'trophy_pet', 'giant', 'pet', 'pet_owner'] as $page) {
            foreach (Refusals::ON_PAGE[$page] as $code) {
                $this->assertStringNotContainsString('Bust', Refusals::message($page, $code), "{$page}/{$code} sends the visitor to the bust");
            }
        }
        $this->assertStringContainsString('hotovou figuru z nabídky', Refusals::message('trophy', 'cropped'));
        $this->assertStringContainsString('popište slovy', Refusals::message('trophy', 'cropped'));
        $this->assertStringContainsString('vlastní 3D model', Refusals::message('giant', 'cropped'));
        $this->assertStringContainsString('Jen mazlíček', Refusals::message('pet_owner', 'no_person'));
        // nobody is promised a person, and the farm has no city
        foreach (self::LOCALES as $locale) {
            foreach ($this->lines($locale) as $key => $text) {
                if (str_starts_with((string) $key, 'refusal.')) {
                    $this->assertDoesNotMatchRegularExpression('/designér|grafik|designer will|diseñador|Praze|Prague|Praga/i', (string) $text, "{$key} in {$locale}");
                }
            }
        }
    }

    public function test_every_word_the_photo_check_is_told_to_answer_is_known(): void
    {
        $source = (string) file_get_contents(app_path('Engines/Vision/VisionDescriber.php'));
        preg_match_all('/"([a-z]+(?:_[a-z]+)*)" when/', $source, $m);
        $told = array_values(array_unique($m[1]));
        $this->assertNotEmpty($told);
        $this->assertEqualsCanonicalizing(Refusals::CHECK_WORDS, array_values(array_unique([...$told, 'cropped'])), 'a new word of the check needs its sentences (Refusals::CHECK_WORDS, ON_PAGE, lang/src/pass_log.json)');
        $this->assertStringContainsString('exactly the word "cropped"', $source);
    }

    public function test_a_free_sentence_of_the_check_is_sorted_and_an_unknown_one_gets_the_general_sentence(): void
    {
        $this->assertSame('cropped', Refusals::photoCode('cropped'));
        $this->assertSame('cropped', Refusals::photoCode('Cropped.'));
        $this->assertSame('several_people', Refusals::photoCode('several_people'));
        $this->assertSame('several', Refusals::photoCode('several animals'));
        $this->assertSame('unclear', Refusals::photoCode('No clear single subject is visible'));
        $this->assertSame('content', Refusals::photoCode('The photo contains nudity'));
        $this->assertSame('content', Refusals::photoCode('weapon presented as the main subject'));
        $this->assertSame('cropped', Refusals::photoCode('the person is cut off at the waist'));
        $this->assertSame('unknown', Refusals::photoCode('something else entirely'));
        $this->assertSame('unknown', Refusals::photoCode(''));
        // a word of the check on a page that has no sentence for it: that page's general one, never an empty line
        app()->setLocale('cs');
        $this->assertSame(Refusals::message('bust', 'unknown'), Refusals::message('bust', 'no_animal'));
    }

    public function test_every_page_that_asks_for_a_model_brings_its_sentences_and_its_script_shows_them(): void
    {
        $pages = 0;
        foreach (glob(resource_path('views/tools/*.blade.php')) ?: [] as $view) {
            $source = (string) file_get_contents($view);
            if (! str_contains($source, "route('api.generate.store')") && ! str_contains($source, "route('api.part.design')")) {
                continue;
            }
            $pages++;
            $this->assertMatchesRegularExpression('/window\.MP_REFUSALS = @json\(\\\\App\\\\Domain\\\\Generation\\\\Refusals::forPage\(\'('.implode('|', Refusals::PAGES).')\'\)\)/', $source,
                basename($view).' asks for a model but brings no refusal texts (window.MP_REFUSALS)');
        }
        $this->assertGreaterThanOrEqual(5, $pages);
        foreach (glob(resource_path('js/calc/*.ts')) ?: [] as $script) {
            $source = (string) file_get_contents($script);
            if (str_contains($source, 'fetch(cfg.generate') || str_contains($source, 'post(cfg.generate') || str_contains($source, 'post(cfg.design')) {
                $this->assertStringContainsString("from './refusal'", $source, basename($script).' sends a model request but does not show a refusal (refusal.ts)');
            }
        }
    }

    /** The photo check answers "cropped": each page gets its own sentence in the answer, and the old fields stay. */
    public function test_a_refused_photo_is_answered_in_the_words_of_the_page(): void
    {
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 50]);
        Storage::fake('models');
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => false, 'subject' => 'person', 'reason' => 'cropped'])]]])]);
        $send = fn (array $more) => $this->post('/api/generate', ['image' => UploadedFile::fake()->image('face.jpg', 600, 800), 'consent' => 1] + $more, ['Accept' => 'application/json']);

        foreach ([
            'figure' => ['kind' => 'figure'],
            'trophy' => ['kind' => 'figure', 'tool' => 'trophy'],
            'trophy_pet' => ['kind' => 'pet', 'tool' => 'trophy'],
            'giant' => ['kind' => 'figure', 'page' => 'giant'],
            'pet' => ['kind' => 'pet'],
            'pet_owner' => ['kind' => 'pet', 'with_person' => '1'],
        ] as $page => $fields) {
            $send($fields)->assertStatus(422)
                ->assertJsonPath('error', 'photo_rejected')->assertJsonPath('reason', 'cropped')->assertJsonPath('view', 'front')
                ->assertJsonPath('code', 'cropped')
                ->assertJsonPath('title', 'Tuhle fotku jsme nepřijali')
                ->assertJsonPath('message', __("refusal.{$page}.cropped"));
        }
    }

    /**
     * Roman, 8 Dec 2026 (the monsters customers made): a bust of a photo without a person (request 382, two dogs on a blanket),
     * a bust of a hidden face and a pet lying on its back (request 373) are refused before anything is made, each with the
     * plain reason and what to do instead.
     */
    public function test_a_bust_without_a_face_and_a_pet_on_its_back_are_refused_with_their_reason(): void
    {
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 50]);
        Storage::fake('models');
        Storage::fake('local');
        Http::preventStrayRequests();
        $answer = 'no_person';
        $told = [];
        Http::fake(['api.anthropic.com/*' => function ($r) use (&$answer, &$told) {
            $told[] = (string) $r['system'];

            return Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => false, 'subject' => 'other', 'reason' => $answer])]]]);
        }]);
        $send = fn (array $more) => $this->post('/api/generate', ['image' => UploadedFile::fake()->image('photo.jpg', 600, 800), 'consent' => 1] + $more, ['Accept' => 'application/json']);
        app()->setLocale('cs');

        foreach (['no_person' => 'bust', 'cropped' => 'bust', 'face_hidden' => 'bust', 'pose' => 'pet'] as $code => $kind) {
            $answer = $code;
            $send(['kind' => $kind])->assertStatus(422)->assertJsonPath('error', 'photo_rejected')->assertJsonPath('code', $code)
                ->assertJsonPath('title', 'Tuhle fotku jsme nepřijali')->assertJsonPath('message', __("refusal.{$kind}.{$code}"));
        }
        $this->assertStringContainsString('This photo is for a BUST', $told[0]);
        $this->assertStringContainsString('"face_hidden" when the face cannot be seen', $told[0]);
        $this->assertStringContainsString('Glasses, sunglasses, a hat', $told[0], 'what is no reason is said too');
        $this->assertStringContainsString('"pose" when the animal lies on its back', end($told));
        $this->assertStringContainsString('curled up, sitting or standing is fine', end($told));
        // the pet with its owner and the trophy's animal are checked for the pose as well, each page with its own sentence
        $answer = 'pose';
        $send(['kind' => 'pet', 'with_person' => '1'])->assertStatus(422)->assertJsonPath('message', __('refusal.pet_owner.pose'));
        $send(['kind' => 'pet', 'tool' => 'trophy'])->assertStatus(422)->assertJsonPath('message', __('refusal.trophy_pet.pose'));
        // a figure is no bust: its check knows nothing of faces
        $answer = 'cropped';
        $send(['kind' => 'figure'])->assertStatus(422);
        $this->assertStringNotContainsString('This photo is for a BUST', end($told));
        $this->assertSame(0, GenerationRequest::count());
    }

    public function test_a_free_reason_gets_the_pages_sentence_and_keeps_its_raw_words_in_the_answer(): void
    {
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 50]);
        Storage::fake('models');
        Storage::fake('local');
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => false, 'subject' => 'other', 'reason' => 'No clear single subject is visible'])]]])]);
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('room.jpg', 600, 800), 'kind' => 'bust', 'consent' => 1], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('reason', 'No clear single subject is visible')->assertJsonPath('code', 'unclear')->assertJsonPath('message', __('refusal.bust.unclear'));
    }

    public function test_a_missing_field_is_said_in_the_visitors_language_not_in_the_frameworks_english(): void
    {
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k']);
        Storage::fake('local');
        Http::fake();
        // the consent box not ticked (the trophy page)
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'figure', 'tool' => 'trophy'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error', 'validation')->assertJsonPath('code', 'consent')->assertJsonPath('message', __('refusal.any.consent'))
            ->assertJsonPath('title', 'Ještě něco chybí')->assertJsonValidationErrors(['consent']);
        // a description of two letters
        $this->postJson('/api/generate', ['prompt' => 'ab', 'tool' => 'trophy'])->assertStatus(422)->assertJsonPath('code', 'prompt')->assertJsonPath('message', __('refusal.any.prompt'));
        // a file that is no picture
        $this->post('/api/generate', ['image' => UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf'), 'kind' => 'bust', 'consent' => 1], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('code', 'not_image');
        Http::assertNothingSent();
    }

    public function test_a_reached_limit_says_what_is_next_and_what_the_page_still_offers(): void
    {
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => '', 'ai.daily_limits.generate_guest' => 0, 'ai.daily_limits.generate_user' => 3]);
        Storage::fake('models');
        Storage::fake('local');
        $r = $this->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'figure', 'tool' => 'trophy', 'consent' => 1], ['Accept' => 'application/json'])
            ->assertStatus(429)->assertJsonPath('error', 'daily_limit')->assertJsonPath('code', 'limit')->assertJsonPath('title', 'Dnes už další model nevytvoříme');
        $this->assertStringContainsString('Dnešní limit modelů zdarma (0) je vyčerpaný.', $r->json('message'));
        $this->assertStringContainsString('S účtem zdarma jich máte 3 denně', $r->json('message'));
        $this->assertStringContainsString('Hotové figury z nabídky', $r->json('message'));
    }
}
