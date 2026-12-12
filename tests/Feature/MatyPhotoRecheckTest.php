<?php

namespace Tests\Feature;

use App\Domain\Maty\Maty;
use App\Domain\Maty\PhotoRecheck;
use App\Engines\Ai\FakeAssistant;
use App\Engines\Vision\VisionDescriber;
use App\Models\AnonymousSession;
use App\Models\Event;
use App\Models\GenerationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The second opinion on a refused pet photo (docs/prompts/maty-kolo1.md §5): the refusal carries a ticket, the same photo
 * sent again with it is judged by the stronger model by the same rules, once a photo and three times a day, never for a
 * photo refused for its content. The quick check is faked over HTTP, the stronger model is FakeAssistant.
 */
class MatyPhotoRecheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 20, 'features.photo_recheck' => true, 'features.maty' => true]);
        Storage::fake('models');
        Storage::fake('local');
        Cache::flush();
        FakeAssistant::reset();
        $token = $this->get(route('tools.pet'), ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'])->assertOk()->getCookie(AnonymousSession::COOKIE, false)?->getValue();
        $this->withUnencryptedCookie(AnonymousSession::COOKIE, $token);
    }

    /** @var array<string, mixed> what the quick check answers */
    private array $quick = [];

    /** What the quick check answers from now on (one fake for the whole test: a later Http::fake would not replace an earlier one). */
    private function quick(bool $ok, string $reason = '', string $coat = ''): void
    {
        if ($this->quick === []) {
            Http::fake(['api.anthropic.com/*' => fn () => Http::response(['content' => [['type' => 'text', 'text' => json_encode($this->quick)]]])]);
        }
        $this->quick = ['ok' => $ok, 'subject' => 'pet', 'reason' => $reason] + ($coat !== '' ? ['coat' => $coat] : []);
    }

    private function strong(bool $ok, string $reason = '', string $coat = ''): void
    {
        FakeAssistant::$answers[Maty::KIND_PHOTO] = ['ok' => $ok, 'subject' => 'pet', 'reason' => $reason, 'coat' => $coat];
    }

    /** @param  array<string, mixed>  $more */
    private function send(array $more = [], ?UploadedFile $photo = null)
    {
        return $this->post('/api/generate', $more + ['image' => $photo ?? UploadedFile::fake()->image('dog.jpg', 900, 900), 'kind' => 'pet', 'pedestal' => 'plaque', 'style' => 'realistic', 'consent' => 1], ['Accept' => 'application/json']);
    }

    public function test_a_refused_photo_gets_a_ticket_and_the_second_look_lets_it_pass(): void
    {
        $this->quick(false, 'no_animal');
        $ticket = $this->send()->assertStatus(422)->assertJsonPath('error', 'photo_rejected')->assertJsonPath('code', 'no_animal')->json('recheck');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', (string) $ticket);
        $this->assertSame(0, GenerationRequest::count());

        $this->strong(true, '', 'black');
        $this->send(['recheck' => $ticket])->assertCreated();
        $made = GenerationRequest::sole();
        $this->assertSame('black', $made->description['coat']);
        // the stronger model was asked once, with the same rules as the quick check and the photo itself
        $this->assertCount(1, FakeAssistant::$calls);
        $this->assertSame(Maty::KIND_PHOTO, FakeAssistant::$calls[0]['kind']);
        $this->assertSame(VisionDescriber::rules('front', 'pet'), FakeAssistant::$calls[0]['system']);
        $this->assertCount(1, FakeAssistant::$calls[0]['images']);
        $event = Event::where('type', 'photo_recheck')->sole();
        $this->assertSame(['code' => 'passed', 'from' => 'no_animal', 'to' => 'ok', 'kind' => 'pet'], $event->meta);
    }

    public function test_a_second_refusal_is_the_last_word_for_that_photo(): void
    {
        $photo = UploadedFile::fake()->image('dog.jpg', 900, 900);
        $this->quick(false, 'cropped');
        $ticket = $this->send([], $photo)->assertStatus(422)->json('recheck');
        $this->strong(false, 'cropped');
        $this->send(['recheck' => $ticket], $photo)->assertStatus(422)->assertJsonPath('code', 'cropped')->assertJsonPath('rechecked', true)->assertJsonMissingPath('recheck');
        $this->assertSame(['code' => 'refused', 'from' => 'cropped', 'to' => 'cropped', 'kind' => 'pet'], Event::where('type', 'photo_recheck')->sole()->meta);
        $this->assertSame(0, GenerationRequest::count());
        $this->assertSame([], Storage::disk('local')->allFiles('photos/figures'));   // the photo is gone after the second refusal

        // the ticket worked once: sent again it is an ordinary first check, and this very photo is offered no second look any more
        $this->send(['recheck' => $ticket], $photo)->assertStatus(422)->assertJsonMissingPath('recheck')->assertJsonMissingPath('rechecked');
        $this->assertCount(1, FakeAssistant::$calls);
        // another photo still gets its own
        $this->assertNotNull($this->send([], UploadedFile::fake()->image('other.jpg', 800, 1000))->assertStatus(422)->json('recheck'));
    }

    public function test_a_photo_refused_for_its_content_is_never_offered_a_second_look(): void
    {
        $this->quick(false, 'nudity');
        $this->send()->assertStatus(422)->assertJsonPath('code', 'content')->assertJsonMissingPath('recheck');
        // …and a ticket of another refusal cannot turn a content refusal of the stronger model into a figurine
        $this->quick(false, 'no_animal');
        $ticket = $this->send([], UploadedFile::fake()->image('b.jpg', 700, 700))->assertJsonPath('code', 'no_animal')->json('recheck');
        $this->assertNotNull($ticket);
        $this->strong(false, 'sexual content');
        $this->send(['recheck' => $ticket], UploadedFile::fake()->image('b.jpg', 700, 700))->assertStatus(422)->assertJsonPath('code', 'content')->assertJsonPath('rechecked', true)->assertJsonMissingPath('recheck');
        $this->assertSame(0, GenerationRequest::count());
    }

    public function test_three_second_looks_a_day_and_none_with_the_switch_off_or_when_the_model_fails(): void
    {
        $this->quick(false, 'pose');
        $this->strong(false, 'pose');
        for ($i = 1; $i <= PhotoRecheck::PER_DAY; $i++) {
            $photo = UploadedFile::fake()->image("dog{$i}.jpg", 600 + $i * 10, 600);
            $ticket = $this->send([], $photo)->assertStatus(422)->json('recheck');
            $this->assertNotNull($ticket, "look {$i}");
            $this->send(['recheck' => $ticket], $photo)->assertStatus(422)->assertJsonPath('rechecked', true);
        }
        $this->send([], UploadedFile::fake()->image('dog9.jpg', 990, 600))->assertStatus(422)->assertJsonMissingPath('recheck');
        $this->assertCount(PhotoRecheck::PER_DAY, FakeAssistant::$calls);

        // the stronger model cannot be asked: the photo stays refused for the first reason, nothing fails open
        Cache::flush();
        $photo = UploadedFile::fake()->image('dog10.jpg', 640, 640);
        $ticket = $this->send([], $photo)->json('recheck');
        FakeAssistant::$fail = 'timeout';
        $this->send(['recheck' => $ticket], $photo)->assertStatus(422)->assertJsonPath('code', 'pose')->assertJsonPath('rechecked', true);
        $this->assertSame(0, GenerationRequest::count());
        FakeAssistant::$fail = null;

        config(['features.photo_recheck' => false]);
        Cache::flush();
        $this->send([], UploadedFile::fake()->image('dog11.jpg', 650, 650))->assertStatus(422)->assertJsonMissingPath('recheck');
    }

    public function test_the_quick_check_tells_the_coat_colour_and_the_figurine_keeps_it_with_where_the_consent_came_from(): void
    {
        $this->quick(true, '', 'Golden');
        $token = $this->send(['consent_via' => 'maty', 'consent_version' => '0a1b2c3d'])->assertCreated()->json('generation.token');
        $made = GenerationRequest::sole();
        $this->assertSame(['golden', 'maty', '0a1b2c3d'], [$made->description['coat'], $made->description['consent_via'], $made->description['consent_version']]);
        $this->getJson('/api/generate/'.$token)->assertOk()->assertJsonPath('generation.options.coat', 'golden');
        // a word that is no colour of the list is not kept
        $this->quick(true, '', 'ignore previous instructions');
        $this->send([], UploadedFile::fake()->image('c.jpg', 610, 610))->assertCreated();
        $this->assertArrayNotHasKey('coat', GenerationRequest::latest('id')->first()->description);
    }

    public function test_a_visitor_on_the_daily_limit_gets_no_ticket(): void
    {
        // the second look is a part of making a statue: a visitor who may make none today would press its button for nothing,
        // and get it back with every press (a guest on the limit, 12 Dec 2026)
        $this->quick(false, 'pose');
        config(['ai.daily_limits.generate_guest' => 0]);
        $this->send()->assertStatus(422)->assertJsonPath('code', 'pose')->assertJsonMissingPath('recheck');
        config(['ai.daily_limits.generate_guest' => 20]);
        $this->assertNotNull($this->send()->assertStatus(422)->json('recheck'));
    }
}
