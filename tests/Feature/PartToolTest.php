<?php

namespace Tests\Feature;

use App\Domain\Design\PartDesign;
use App\Domain\Design\ScadDesigner;
use App\Domain\Intake\IntakeDesign;
use App\Domain\Intake\IntakeRouter;
use App\Domain\Stats\ActivityStream;
use App\Engines\Ai\FakeAssistant;
use App\Engines\Scad\FakeScadRenderer;
use App\Models\Event;
use App\Models\GenerationRequest;
use App\Models\Intake;
use App\Models\IntakeRequest;
use App\Models\ModelFile;
use App\Support\NextStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The tool page of a technical part (docs/AV.md, round 2): the window with three photos, the question about dimensions with estimates, the
 * design from photos, the router's way to the page, and "write to me when it can be done" when the machine could not. The model and OpenSCAD are
 * the suite's fakes (FakeAssistant, FakeScadRenderer: a box of the values w, d, h); nothing real is called.
 */
class PartToolTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        FakeAssistant::reset();
        FakeScadRenderer::reset();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->withHeaders(['User-Agent' => self::PHONE, 'Accept-Language' => 'cs']);
        config(['home.intake.spam.require_stamp' => false, 'farm.settings.intake_reply_hours' => 24]);
        IntakeDesign::save(['enabled' => false, 'param_enabled' => true]);
    }

    /** What the model answers to the question about dimensions: two numbers with their estimates. */
    private function askAnswer(array $more = []): array
    {
        $q = fn (string $key, string $cs, float $estimate, string $source) => ['key' => $key, 'label' => ['cs' => $cs, 'en' => $cs.' (en)', 'es' => $cs.' (es)'], 'estimate' => $estimate, 'unit' => 'mm', 'min' => 5, 'max' => 100, 'step' => 0.5, 'source' => $source];

        return $more + ['ok' => true, 'why' => ['cs' => '', 'en' => '', 'es' => ''], 'kind_en' => 'spur gear', 'questions' => [$q('w', 'Šířka', 30, 'photo'), $q('d', 'Hloubka', 20, 'default')],
            'note' => ['cs' => 'Odhad je z fotky.', 'en' => 'The estimate is from the photo.', 'es' => 'La estimación es de la foto.']];
    }

    private function designAnswer(array $more = []): array
    {
        $param = fn (string $key, string $cs, float $value) => ['key' => $key, 'label' => ['cs' => $cs, 'en' => $key, 'es' => $key], 'value' => $value, 'min' => 5, 'max' => 100, 'step' => 1, 'unit' => 'mm', 'source' => 'given'];

        return $more + [
            'ok' => true, 'why' => ['cs' => '', 'en' => '', 'es' => ''], 'name_en' => 'Test part',
            'script' => "w = 30;\nd = 20;\nh = 10;\ncube([w, d, h]);\n",
            'params' => [$param('w', 'Šířka', 30), $param('d', 'Hloubka', 20), $param('h', 'Výška', 10)],
            'summary' => ['cs' => 'Kvádr 30 × 20 × 10 mm.', 'en' => 'A box of 30 x 20 x 10 mm.', 'es' => 'Una caja de 30 x 20 x 10 mm.'],
            'notes' => ['cs' => 'Nevíme, zda bude pasovat.', 'en' => 'We cannot know whether it fits.', 'es' => 'No sabemos si encajará.'],
        ];
    }

    /** The designer is asked two kinds of question: the one about dimensions has its own rules (no script is written there). */
    private function designer(?array $ask = null, ?array $design = null): void
    {
        FakeAssistant::$answers['designer'] = fn (string $system) => str_contains($system, 'You write no script here') ? ($ask ?? $this->askAnswer()) : ($design ?? $this->designAnswer());
    }

    private function calls(bool $ask): array
    {
        return array_values(array_filter(FakeAssistant::$calls, fn ($c) => $c['kind'] === 'designer' && str_contains($c['system'], 'You write no script here') === $ask));
    }

    private function photo(string $name = 'part.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 120, 90);
    }

    private function ask(array $data): TestResponse
    {
        return $this->post(route('api.part.ask'), $data, ['Accept' => 'application/json']);
    }

    private function design(array $data): TestResponse
    {
        return $this->post(route('api.part.design'), $data, ['Accept' => 'application/json']);
    }

    private function handed(string $html, string $name): array
    {
        $this->assertSame(1, preg_match('/window\.'.$name.' = JSON\.parse\(\'(.*?)\'\);/s', $html, $m), $name.' is on the page');

        return json_decode((string) json_decode('"'.$m[1].'"'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The binding price before the slice (docs/AN.md §27): the page gets the number the waiting order will show, and no number when the farm gives none. */
    public function test_the_page_gets_the_binding_price_of_the_waiting_order_before_it_is_made(): void
    {
        $this->seed(\Database\Seeders\FarmSeeder::class);
        config(['farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true]);
        // an account: a guest's file belongs to the session of the request that made it, and a test keeps no cookie between requests
        $this->actingAs(\App\Models\User::factory()->create());
        $this->designer();
        $r = $this->design(['text' => 'kvádr 30 × 20 × 10 mm'])->assertCreated();
        $token = $r->json('generation.token');
        $uuid = $r->json('generation.file.uuid');
        $this->assertNotNull($uuid);

        $quote = $this->getJson(route('api.part.quote', $token).'?copies=2')->assertOk()->json('quote');
        $this->assertNotNull($quote, 'the farm prices the part before any slice');
        $this->assertGreaterThan(0, $quote['total']);
        $this->assertGreaterThan(0, $quote['minutes']);
        $this->assertGreaterThan(0, $quote['grams']);
        $this->assertSame('CZK', $quote['currency']);

        // the very number the order shows at once (the same machine, kind and defaults)
        $url = $this->postJson('/farm/orders', ['file' => $uuid, 'copies' => 2, 'from' => 'tool'])->assertCreated()->json('url');
        $order = \App\Models\FarmOrder::where('token', basename((string) $url))->firstOrFail();
        $this->assertSame(\App\Models\FarmOrder::STATUS_AWAITING_CHOICES, $order->status);
        $this->assertEqualsWithDelta($quote['total'], (float) $order->price_total, 0.01, 'the page promised what the order asks');

        // without the price before the slice the page keeps its range from the estimate
        config(['farm.quote_before_slice' => false]);
        $this->getJson(route('api.part.quote', $token))->assertOk()->assertJsonPath('quote', null);
        $this->getJson(route('api.part.quote', 'nosuchtoken'))->assertNotFound();
    }

    public function test_the_page_has_the_window_with_three_hinted_photos_the_tiles_and_the_folded_rest(): void
    {
        $html = (string) $this->get('/tools/part')->assertOk()->getContent();
        foreach (['Samotný díl', 'Kam patří', 'Vedle pravítka', 'id="part-drop"', 'id="part-text"', 'Navrhnout díl', 'id="part-blocker"', 'id="part-fail"', 'Nahrát vlastní model', 'Dejte mi vědět e-mailem'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('data-slot="part"', $html);
        $this->assertStringContainsString('data-slot="place"', $html);
        $this->assertStringContainsString('data-slot="ruler"', $html);
        // the two tiles, the range of the price, the wish in words, and everything else under one folded "More settings"
        $this->assertStringContainsString('id="sec-dims"', $html);
        $this->assertStringContainsString('id="sec-color"', $html);
        $this->assertStringContainsString('id="part-price"', $html);
        $this->assertStringContainsString('id="part-refine"', $html);
        $this->assertMatchesRegularExpression('/<details id="sec-print"[^>]*>\s*<summary[^>]*>Další nastavení<\/summary>/', $html);
        $this->assertStringNotContainsString('id="sec-print" data-section', $html, 'the material and the pieces are no numbered step here');
        $this->assertStringContainsString('id="param-material"', $html);
        // the size is the part's own dimensions: no size tile
        $this->assertStringNotContainsString('size-generated', $html);
        // the way into the order, and the phone's bar over it with the price mirrored
        $this->assertStringContainsString('id="tool-go"', $html);
        $this->assertStringContainsString('data-price-from="part-price-amount"', $html);
        $this->assertStringContainsString('data-for="tool-go"', $html);
        // the page's script reads it
        foreach (['ask' => 'api.part.ask', 'design' => 'api.part.design', 'later' => 'api.part.later'] as $field => $route) {
            $this->assertStringContainsString($field.': '.json_encode(route($route)), $html, 'the script knows where to post: '.$field);
        }
        $this->assertSame('part', $this->handed($html, 'MP_TOOL')['module']);

        // three languages, in the tool's own words
        $this->get('/en/tools/part')->assertOk()->assertSee('The part itself')->assertSee('Where it belongs')->assertSee('Next to a ruler')->assertSee('More settings');
        $this->get('/es/tools/part')->assertOk()->assertSee('La pieza sola')->assertSee('Dónde va')->assertSee('Junto a una regla')->assertSee('Más ajustes');
        // the page for search engines: the texts under the form
        $this->get('/tools/part')->assertSee('Náhradní díl na míru z fotky nebo popisu');
        $this->get('/tools')->assertOk()->assertSee(route('tools.part'), false);
        $this->get('/sitemap.xml')->assertOk();
    }

    public function test_a_switched_off_designer_says_the_tool_is_unavailable_and_the_router_does_not_know_it(): void
    {
        IntakeDesign::save(['enabled' => false, 'param_enabled' => false]);
        $this->get('/tools/part')->assertOk()->assertSee('Návrhář dílů je teď dočasně nedostupný')->assertDontSee('id="part-drop"', false);
        $this->get('/tools')->assertOk()->assertDontSee(route('tools.part'), false);
        $this->ask(['text' => 'ozubené kolo 30 zubů'])->assertStatus(503)->assertJsonPath('error', 'unavailable');
        $this->design(['text' => 'ozubené kolo 30 zubů'])->assertStatus(503);
        $this->assertArrayNotHasKey('part', IntakeRouter::tools());
        $this->assertArrayHasKey('part', IntakeRouter::TOOLS);
        // a model that names it anyway does not send a visitor to a page that says it is unavailable
        $this->assertNull(IntakeRouter::decide(['route' => 'tool', 'tool_key' => 'part', 'confidence' => 0.9], false, 'cs')['tool_key']);
        FakeAssistant::$answers['intake'] = ['route' => 'human', 'tool_key' => null, 'params' => [], 'summary' => ['cs' => 'a', 'en' => 'a', 'es' => 'a'], 'questions' => [], 'alternatives' => [], 'reason' => '', 'prompt_en' => '', 'photo' => 'none', 'confidence' => 0.5];
        $this->post('/intake', ['text' => 'ozubené kolo'], ['Accept' => 'application/json'])->assertCreated();
        $this->assertStringNotContainsString("\npart |", IntakeRouter::user(Intake::firstOrFail()), 'the catalogue the model sees has no part while the designer is off');
        $this->assertStringContainsString('only parts with dimensions', IntakeRouter::system());

        IntakeDesign::save(['enabled' => false, 'param_enabled' => true]);
        $this->get('/tools/part')->assertOk()->assertSee('id="part-drop"', false);
        $this->assertStringContainsString("\npart |", IntakeRouter::user(Intake::firstOrFail()));
    }

    public function test_the_question_gets_the_photos_with_their_meaning_and_returns_fields_with_estimates(): void
    {
        $this->designer();
        $r = $this->ask(['text' => 'ozubené kolo do vrtačky', 'image' => $this->photo(), 'image_ruler' => $this->photo('ruler.jpg'), 'consent' => 1])->assertOk();
        $r->assertJsonPath('ok', true)->assertJsonPath('kind', 'spur gear')->assertJsonPath('note', 'Odhad je z fotky.');
        $this->assertCount(2, $r->json('questions'));
        $this->assertEquals(['key' => 'w', 'label' => 'Šířka', 'estimate' => 30, 'unit' => 'mm', 'min' => 5, 'max' => 100, 'step' => 0.5, 'source' => 'photo'], $r->json('questions.0'));
        $this->assertSame('default', $r->json('questions.1.source'));

        $calls = $this->calls(true);
        $this->assertCount(1, $calls);
        $this->assertCount(2, $calls[0]['images'], 'both photos reach the model');
        $this->assertStringContainsString('Photos of the thing are attached, in this order: 1) the part itself; 2) the part next to a ruler (the scale).', $calls[0]['user']);
        $this->assertStringContainsString('ozubené kolo do vrtačky', $calls[0]['user']);
        $this->assertStringContainsString('a ruler is a real scale', $calls[0]['system']);
        $this->assertSame([], $this->calls(false), 'no script was written for a question');

        // the answer is kept with the intake, the photos stay with it, the question is no free design
        $intake = Intake::where('token', $r->json('intake'))->firstOrFail();
        $this->assertSame('w', $intake->answer['part_ask']['questions'][0]['key']);
        $this->assertSame(['part', 'ruler'], array_keys($intake->answer['part_photos']));
        $this->assertTrue(Storage::disk('local')->exists($intake->answer['part_photos']['part']));
        $this->assertSame('object', $intake->answer['photo']);
        $this->assertSame(Intake::KIND_PHOTO, $intake->kind);
        $this->assertTrue($intake->hasPhoto());
        $this->assertSame('part', $intake->tool_key);
        $this->assertSame(0, GenerationRequest::count());
        $this->assertSame(0, IntakeDesign::used('127.0.0.1', null, null));
    }

    public function test_the_question_waits_for_a_photo_or_a_sentence_and_a_consent_for_a_photo(): void
    {
        $this->designer();
        $this->ask([])->assertStatus(422)->assertJsonPath('error', 'need_input');
        $this->ask(['image' => $this->photo()])->assertStatus(422);       // a photo without the consent
        $this->assertSame([], FakeAssistant::$calls);
        // words alone are enough, and say so to the model
        $this->ask(['text' => 'redukce z 16 na 20 mm'])->assertOk();
        $this->assertStringContainsString('No photo was attached.', $this->calls(true)[0]['user']);
    }

    public function test_a_model_that_cannot_be_reached_or_says_no_still_leaves_the_visitor_a_way(): void
    {
        FakeAssistant::$fail = 'model down';
        $r = $this->ask(['text' => 'redukce z 16 na 20 mm'])->assertOk();
        $r->assertJsonPath('ok', true)->assertJsonPath('questions', [])->assertJsonPath('failed', true);   // no question is no stop: the part is designed on its defaults
        FakeAssistant::reset();
        $this->designer($this->askAnswer(['ok' => false, 'questions' => [], 'why' => ['cs' => 'Z toho nic neuděláme.', 'en' => 'We cannot make anything of that.', 'es' => 'No podemos hacer nada con eso.']]));
        $this->ask(['text' => 'něco hezkého'])->assertOk()->assertJsonPath('ok', false)->assertJsonPath('why', 'Z toho nic neuděláme.');
    }

    public function test_validate_ask_repairs_what_a_page_can_and_drops_what_it_cannot(): void
    {
        $q = fn (array $more) => $more + ['key' => 'teeth', 'label' => ['cs' => 'Zuby', 'en' => 'Teeth', 'es' => ''], 'estimate' => 30, 'unit' => 'ks', 'min' => 10, 'max' => 20, 'step' => 0, 'source' => 'photo'];
        $clean = ScadDesigner::validateAsk(['ok' => true, 'kind_en' => 'gear', 'questions' => [
            $q([]), $q(['key' => 'Bad Key']), $q(['key' => 'teeth']), $q(['key' => 'b', 'estimate' => 'x']), $q(['key' => 'c', 'source' => 'rumour', 'unit' => 'in']), $q(['key' => 'd']), $q(['key' => 'e']),
        ], 'note' => ['cs' => '', 'en' => '', 'es' => '']]);
        $this->assertSame(['teeth', 'c', 'd'], array_column($clean['questions'], 'key'), 'bad keys, doubles and a missing number are dropped, three at most');
        $this->assertSame([10.0, 30.0, 1.0], [$clean['questions'][0]['min'], $clean['questions'][0]['max'], $clean['questions'][0]['step']], 'the range is widened to hold the estimate, the step defaults');
        $this->assertSame('Teeth', $clean['questions'][0]['label']['es'], 'a missing language is filled from English');
        $this->assertSame(['default', ''], [$clean['questions'][1]['source'], $clean['questions'][1]['unit']]);
        $this->assertNull($clean['note']);
    }

    public function test_the_design_makes_a_part_from_the_photos_and_the_confirmed_dimensions_and_forgets_the_photos(): void
    {
        $seen = [];
        FakeAssistant::$answers['designer'] = function (string $system, string $user, array $images) use (&$seen) {
            if (str_contains($system, 'You write no script here')) {
                return $this->askAnswer();
            }
            // while the design runs its copies of the photos are there; when it ends they are gone
            $seen = ['images' => $images, 'exist' => array_map('is_file', $images), 'user' => $user];

            return $this->designAnswer();
        };
        $asked = $this->ask(['text' => 'ozubené kolo do vrtačky', 'image' => $this->photo(), 'image_place' => $this->photo('place.jpg'), 'consent' => 1])->assertOk();
        $intake = $asked->json('intake');

        // the customer keeps the width as estimated and types another depth; no photo is sent again
        $r = $this->design(['intake' => $intake, 'text' => 'ozubené kolo do vrtačky Bosch', 'answers' => ['w' => '30', 'd' => '24.5'], 'consent' => 1])->assertCreated();
        $token = $r->json('generation.token');
        $this->assertSame($intake, $r->json('intake'));

        $gen = GenerationRequest::where('token', $token)->firstOrFail();
        $this->assertSame('scad', $gen->type);
        $this->assertSame('done', $gen->status, 'the job ran in the queue of the suite');
        $this->assertNull($gen->target_mm);
        $this->assertEquals(['w' => 30.0, 'd' => 24.5], $gen->description['answers']);
        $this->assertSame(['part', 'place'], $gen->description['photo_roles']);
        // what the model was told: the photos and what each is, and the dimensions as the customer's, with how they came
        $this->assertCount(2, $seen['images']);
        $this->assertSame([true, true], $seen['exist'], 'the photos were there while the part was designed');
        $this->assertStringContainsString('1) the part itself; 2) the place the part belongs to, or the counterpart', $seen['user']);
        $this->assertStringContainsString("<answers>\nw = 30 mm (Šířka (en)): the customer confirmed your estimate (it came from the photo)\nd = 24.5 mm (Hloubka (en)): the customer typed this value\n</answers>", $seen['user']);
        $this->assertStringContainsString('DIMENSIONS THE CUSTOMER GAVE', $this->calls(false)[0]['system']);
        // …and afterwards the run's photos are deleted and forgotten (the intake keeps its own for 30 days)
        $this->assertSame([], Storage::disk('local')->allFiles('photos/parts'));
        $this->assertNull($gen->image_path);
        $this->assertNull($gen->views);
        $this->assertCount(2, Intake::where('token', $intake)->firstOrFail()->answer['part_photos']);

        // the render got the script's values, the file is a generated one of this part
        $this->assertCount(1, FakeScadRenderer::$calls);
        $this->assertEquals(['w' => 30.0, 'd' => 20.0, 'h' => 10.0], FakeScadRenderer::$calls[0]['values']);
        $file = ModelFile::findOrFail($gen->result_model_file_id);
        $this->assertSame($token, $file->origin_ref);
        $this->assertSame('generated', $file->origin);
        $this->assertTrue($file->tool_params['scad']);
        $this->assertTrue(Storage::disk('models')->exists('files/'.$file->uuid.'/original.stl'));

        // one record of the wish: the same intake, now a design made by the page; the counts and the admin see the same as the home page's
        $row = Intake::where('token', $intake)->firstOrFail();
        $this->assertSame(Intake::ROUTE_DESIGN, $row->route);
        $this->assertSame('part', $row->answer['design']['by']);
        $this->assertSame($token, $row->answer['design']['generation']);
        $this->assertSame('photo', $row->answer['design']['from']);
        $this->assertSame('ozubené kolo do vrtačky Bosch', $row->text);
        $this->assertSame(1, IntakeDesign::startedToday(), 'it is counted like a design of the home page');
        $this->assertSame(1, Event::where('type', 'intake_designed')->count());
        $this->assertSame('part', Event::where('type', 'intake_designed')->firstOrFail()->meta['code']);

        // the page opened by the address of the design gets it back, with the dimensions for the sliders
        $show = $this->getJson(route('api.generate.show', $token))->assertOk();
        $show->assertJsonPath('generation.kind', 'scad')->assertJsonPath('generation.design.params.0.key', 'w');
    }

    public function test_the_design_without_a_question_or_a_token_makes_its_own_intake(): void
    {
        $this->designer();
        $this->assertSame(0, Intake::count());
        $r = $this->design(['text' => 'krytka na kolo kočárku, průměr 40 mm'])->assertCreated();
        $intake = Intake::where('token', $r->json('intake'))->firstOrFail();
        $this->assertSame(Intake::KIND_TEXT, $intake->kind);
        $this->assertSame(Intake::ROUTE_DESIGN, $intake->route);
        $this->assertSame('part', $intake->answer['design']['by']);
        $this->assertSame('text', $intake->answer['design']['from']);
        $this->assertSame([], $this->calls(true), 'no question was asked');
        $this->assertSame('done', GenerationRequest::where('type', 'scad')->firstOrFail()->status);
        // an answer to a key nobody asked for is not passed on
        $this->assertSame([], PartDesign::answers($intake, ['x' => 5]));
    }

    public function test_a_refused_photo_stops_the_call_and_names_the_place_and_leaves_no_file(): void
    {
        config(['ai.anthropic.api_key' => 'k']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => false, 'subject' => 'other', 'reason' => 'nudity'])]]])]);
        $this->designer();
        $r = $this->ask(['text' => 'díl', 'image_place' => $this->photo('x.jpg'), 'consent' => 1]);
        $r->assertStatus(422)->assertJsonPath('error', 'photo_rejected')->assertJsonPath('view', 'place')->assertJsonPath('reason', 'nudity');
        $this->assertSame([], FakeAssistant::$calls);
        $intake = Intake::where('token', $r->json('intake'))->firstOrFail();
        $this->assertSame([], Storage::disk('local')->files($intake->dir()));
        // the reason is the only trace: a short code in the admin's stream, with the place of the photo
        $event = Event::where('type', 'photo_rejected')->sole();
        $this->assertSame(['step' => 'place', 'code' => 'nudity', 'kind' => 'part'], $event->meta);
        // the page's own sentence for it
        $this->assertStringContainsString('Tuhle fotku nemůžeme použít', __('part.rejected'));
        // the screening of a part's photo does not refuse a machine or a ruler in the frame for "no clear single subject"
        $this->assertStringContainsString('NOT a reason to refuse', (function () {
            $seen = '';
            Http::fake(function ($request) use (&$seen) {
                $seen = (string) ($request->data()['system'] ?? '');

                return Http::response(['content' => [['type' => 'text', 'text' => '{"ok": true, "subject": "object", "reason": ""}']]]);
            });
            $path = Storage::disk('local')->path('probe.jpg');
            @mkdir(dirname($path), 0777, true);
            $fake = $this->photo();
            file_put_contents($path, file_get_contents($fake->getRealPath()));
            app(\App\Engines\Vision\VisionDescriber::class)->moderate($path, 'front', 'part');

            return $seen;
        })());
    }

    public function test_the_router_sends_a_technical_part_to_the_page_and_the_page_opens_with_its_photo_and_words(): void
    {
        FakeAssistant::$answers['intake'] = [
            'route' => 'tool', 'tool_key' => 'part',
            'params' => ['size_mm' => null, 'colors' => [], 'copies' => null, 'text' => null, 'place' => null, 'kind' => null, 'decor' => null, 'text2' => null, 'number' => null, 'shape' => null],
            'summary' => ['cs' => 'Navrhneme to jako díl s rozměry.', 'en' => 'We design it as a part with dimensions.', 'es' => 'Lo diseñamos como pieza con medidas.'],
            'questions' => [], 'alternatives' => [], 'reason' => 'a part', 'prompt_en' => '', 'photo' => 'object', 'confidence' => 0.9,
        ];
        $r = $this->post('/intake', ['text' => 'ozubené kolo do vrtačky Bosch, 30 zubů', 'photo' => $this->photo('gear.jpg')], ['Accept' => 'application/json'])->assertCreated();
        $r->assertJsonPath('route', 'tool')->assertJsonPath('tool_key', 'part');
        $this->assertSame(route('tools.part').'?intake='.$r->json('token'), $r->json('go'));
        // it is no free shape of the generator and no person's work: nothing else was started
        $this->assertSame(0, GenerationRequest::count());
        $this->assertNull($r->json('actions.start_param'), 'the button of the first round is for the wishes that stayed with a person');
        $this->assertStringContainsString('`tool` `part`', IntakeRouter::system());
        $this->assertStringContainsString('NOT `human`', IntakeRouter::system());

        $html = (string) $this->get('/tools/part?intake='.$r->json('token'))->assertOk()->getContent();
        $intake = $this->handed($html, 'MP_TOOL')['intake'];
        $this->assertSame('part', $intake['tool']);
        $this->assertSame('ozubené kolo do vrtačky Bosch, 30 zubů', $intake['text']);
        $this->assertSame(route('intake.file', $r->json('token')), $intake['file']);
        $this->assertStringContainsString('data-intake-photo', $html, 'the first place takes the photo of the router');
        $this->assertSame(Intake::STATUS_OPENED, Intake::where('token', $r->json('token'))->firstOrFail()->status);

        // the page asks and designs under that very intake: one record of the wish
        $this->designer();
        $a = $this->ask(['intake' => $r->json('token'), 'text' => 'ozubené kolo do vrtačky Bosch, 30 zubů', 'image' => $this->photo('gear.jpg'), 'consent' => 1])->assertOk();
        $this->assertSame($r->json('token'), $a->json('intake'));
        $this->assertSame(1, Intake::count());
    }

    public function test_a_wish_the_keywords_call_technical_goes_to_the_page_while_it_is_on_else_to_a_person(): void
    {
        $this->assertSame('tool', IntakeRouter::guess('náhradní díl na kolečko, rozměr 20 mm', false, 'cs')['route']);
        $this->assertSame('part', IntakeRouter::guess('náhradní díl na kolečko, rozměr 20 mm', false, 'cs')['tool_key']);
        IntakeDesign::save(['enabled' => false, 'param_enabled' => false]);
        $this->assertSame('human', IntakeRouter::guess('náhradní díl na kolečko, rozměr 20 mm', false, 'cs')['route']);
    }

    public function test_a_design_that_cannot_be_done_leaves_two_ways_and_the_e_mail_promises_nobody(): void
    {
        $this->designer(null, $this->designAnswer(['ok' => false, 'why' => ['cs' => 'Tohle z fotky neumím.', 'en' => 'I cannot do this from a photo.', 'es' => 'No puedo con esto.']]));
        $r = $this->design(['text' => 'něco, co neexistuje'])->assertCreated();
        $gen = GenerationRequest::where('token', $r->json('generation.token'))->firstOrFail();
        $this->assertSame('failed', $gen->status);
        $this->assertSame('Tohle z fotky neumím.', $gen->error);
        $this->getJson(route('api.generate.show', $gen->token))->assertJsonPath('generation.status', 'failed')->assertJsonPath('generation.error', 'Tohle z fotky neumím.');

        // the page's own words: no person is promised anywhere on it
        foreach (['cs', 'en', 'es'] as $lang) {
            foreach (['part.failed', 'part.fail.lead', 'part.later.consent', 'part.later.sent', 'part.price.note', 'part.more.note'] as $key) {
                $this->assertDoesNotMatchRegularExpression('/člověk|designér|person|human|designer|persona|diseñador/iu', __($key, [], $lang), "{$key} {$lang}");
            }
        }
        $this->assertSame('Díky, máme to. Až to půjde, napíšeme.', __('part.later.sent'));
        $this->get('/tools/part')->assertSee(route('home').'#hero', false);

        // the e-mail: a request that says `later`, nothing goes out to the customer, the stream and the intake show it
        $intake = $r->json('intake');
        $this->post(route('api.part.later'), ['email' => 'Roman@Example.com', 'intake' => $intake], ['Accept' => 'application/json'])->assertStatus(422);   // no consent
        $this->post(route('api.part.later'), ['email' => 'nonsense', 'consent' => 1, 'intake' => $intake], ['Accept' => 'application/json'])->assertStatus(422);
        $ok = $this->post(route('api.part.later'), ['email' => 'Roman@Example.com', 'consent' => 1, 'intake' => $intake, 'text' => 'něco, co neexistuje'], ['Accept' => 'application/json'])->assertOk();
        $ok->assertJsonPath('message', 'Díky, máme to. Až to půjde, napíšeme.');
        $made = IntakeRequest::firstOrFail();
        $this->assertSame(IntakeRequest::STATUS_LATER, $made->status);
        $this->assertSame('roman@example.com', $made->email);
        $this->assertNotNull($made->consent_at);
        $this->assertSame(Intake::where('token', $intake)->firstOrFail()->id, $made->intake_id);
        Mail::assertNothingQueued();
        Mail::assertNothingSent();
        // twice is one request; the status fits its column
        $this->post(route('api.part.later'), ['email' => 'roman@example.com', 'consent' => 1, 'intake' => $intake], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(1, IntakeRequest::count());
        $this->assertLessThanOrEqual(16, strlen(IntakeRequest::STATUS_LATER));
        // …and without any intake at all it makes one
        $this->post(route('api.part.later'), ['email' => 'jine@example.com', 'consent' => 1, 'text' => 'redukce'], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(2, IntakeRequest::count());

        // the admin sees it in the stream and on the intake
        $this->assertSame(2, Event::where('type', 'intake_later')->count());
        $admin = \App\Models\User::factory()->create();
        $admin->setRole(\App\Models\User::ROLE_ADMIN, true);
        $this->actingAs($admin->fresh())->get(route('admin.intake.show', Intake::where('token', $intake)->firstOrFail()))->assertOk()->assertSee('napíšeme, až to půjde');
        $stream = collect(app(ActivityStream::class)->lines(24))->pluck('label')->all();
        $this->assertContains('Nechal e-mail: napíšeme, až to půjde (návrhář dílů)', $stream);
    }

    public function test_the_colour_goes_on_the_file_the_way_one_colour_of_a_tool_does(): void
    {
        $this->designer();
        $token = $this->design(['text' => 'krytka 40 mm'])->assertCreated()->json('generation.token');
        $this->postJson(route('api.part.color', $token), ['hex' => 'red'])->assertStatus(422);
        $this->postJson(route('api.part.color', $token), ['hex' => '#2A7FD5'])->assertOk();
        $file = ModelFile::findOrFail(GenerationRequest::where('token', $token)->firstOrFail()->result_model_file_id);
        $this->assertSame('#2a7fd5', $file->tool_params['part_colors']['body']['hex']);
        $this->assertTrue($file->tool_params['scad'], 'what the file had stays');
        // the page gets the colour back (a page opened by its address shows the part in it)
        $this->getJson(route('api.generate.show', $token))->assertOk()->assertJsonPath('generation.design.color', '#2a7fd5');

        // a render with other values (the sliders) is a new generation with a new file: the colour comes along (Roman, 1 Dec 2026: the gear went white)
        $child = $this->postJson(route('api.generate.params', $token), ['values' => ['w' => 60, 'd' => 20, 'h' => 10]])->assertOk()->json('generation.token');
        $this->assertNotSame($token, $child);
        $childFile = ModelFile::findOrFail(GenerationRequest::where('token', $child)->firstOrFail()->result_model_file_id);
        $this->assertSame('#2a7fd5', $childFile->tool_params['part_colors']['body']['hex']);
        $this->assertTrue($childFile->tool_params['scad']);
        $this->getJson(route('api.generate.show', $child))->assertOk()->assertJsonPath('generation.design.color', '#2a7fd5');
        // … and a change in words too
        $revised = $this->postJson(route('api.generate.refine', $child), ['instruction' => 'přidej druhou díru'])->assertStatus(201)->json('generation.token');
        $this->assertNotSame($child, $revised);
        $this->getJson(route('api.generate.show', $revised))->assertOk()->assertJsonPath('generation.design.color', '#2a7fd5');
        // a part without a colour picked says so
        $plain = $this->design(['text' => 'krytka 50 mm'])->assertCreated()->json('generation.token');
        $this->getJson(route('api.generate.show', $plain))->assertOk()->assertJsonPath('generation.design.color', null);
    }

    public function test_the_button_into_the_order_is_the_pages_own_where_an_order_can_be_made(): void
    {
        config(['features.marketplace' => false, 'farm.enabled' => true, 'farm.open' => true, 'farm.public' => true, 'farm.slice_on_demand' => true]);
        $this->assertTrue(NextStep::direct('part'));
        $html = (string) $this->get('/tools/part')->assertOk()->getContent();
        $this->assertSame(route('farm.orders.store'), $this->handed($html, 'MP_TOOL')['order']['store'], 'straight to the order, no page of the calculation between');
        $this->assertStringContainsString('<span id="tool-go-label">Objednat tisk</span>', $html, 'the same button on every tool');
        $this->assertStringContainsString(__('param.go.hint.order'), html_entity_decode($html));
        $this->assertNotNull($this->handed($html, 'MP_TOOL')['price'], 'the range of the price is counted in the browser from the farm lists of the page');
        $this->assertSame('Objednat za 120 Kč', __('param.go.buy', ['price' => '120 Kč']), 'the label is ready for the binding price: the sentence of every tool');

        config(['farm.slice_on_demand' => false]);
        $this->assertNull($this->handed((string) $this->get('/tools/part')->assertOk()->getContent(), 'MP_TOOL')['order']);
    }
}
