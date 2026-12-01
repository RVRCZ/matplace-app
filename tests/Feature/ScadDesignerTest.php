<?php

namespace Tests\Feature;

use App\Domain\Design\ScadDesigner;
use App\Domain\Intake\IntakeDesign;
use App\Engines\Ai\FakeAssistant;
use App\Engines\Scad\FakeScadRenderer;
use App\Engines\Scad\ScadResolution;
use App\Models\FarmPrinter;
use App\Models\GenerationRequest;
use App\Models\Intake;
use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The AI designer of technical parts (docs/AV.md): a wish the router hands to a person gets a button that has the model write
 * an OpenSCAD script, the server renders it and the customer moves sliders without the model being asked again. The
 * model and OpenSCAD are fakes (FakeAssistant, FakeScadRenderer: a box of the values w, d, h); nothing real is called.
 */
class ScadDesignerTest extends TestCase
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
        $this->switchOn();
    }

    private function switchOn(bool $on = true): void
    {
        IntakeDesign::save(['enabled' => false, 'param_enabled' => $on]);
    }

    private function routerAnswer(array $more = []): array
    {
        return $more + [
            'route' => 'human', 'tool_key' => null,
            'params' => ['size_mm' => null, 'colors' => [], 'copies' => null, 'text' => null, 'place' => null, 'kind' => null, 'decor' => null, 'text2' => null, 'number' => null, 'shape' => null],
            'summary' => ['cs' => 'Technický díl: ozubené kolo.', 'en' => 'A technical part: a gear.', 'es' => 'Una pieza técnica: un engranaje.'],
            'questions' => ['Kolik zubů?', 'Jaký průměr díry?'], 'alternatives' => [], 'reason' => 'test', 'prompt_en' => '', 'photo' => 'none', 'confidence' => 0.8,
        ];
    }

    /** What the model answers: a box script whose parameters are the box's own sides. */
    private function designerAnswer(array $more = []): array
    {
        $param = fn (string $key, string $cs, float $value) => ['key' => $key, 'label' => ['cs' => $cs, 'en' => $key, 'es' => $key], 'value' => $value, 'min' => 5, 'max' => 100, 'step' => 1, 'unit' => 'mm'];

        return $more + [
            'ok' => true, 'why' => ['cs' => '', 'en' => '', 'es' => ''], 'name_en' => 'Test box',
            'script' => "w = 30;\nd = 20;\nh = 10;\ncube([w, d, h]);\n",
            'params' => [$param('w', 'Šířka', 30), $param('d', 'Hloubka', 20), $param('h', 'Výška', 10)],
            'summary' => ['cs' => 'Kvádr 30 × 20 × 10 mm.', 'en' => 'A box of 30 x 20 x 10 mm.', 'es' => 'Una caja de 30 x 20 x 10 mm.'],
            'notes' => ['cs' => 'Nevíme, zda bude pasovat.', 'en' => 'We cannot know whether it fits.', 'es' => 'No sabemos si encajará.'],
        ];
    }

    private function wish(string $text = 'ozubené kolo do vrtačky Bosch, 50 mm, 30 zubů, díra 10'): Intake
    {
        FakeAssistant::$answers['intake'] = $this->routerAnswer();
        $r = $this->post('/intake', ['text' => $text], ['Accept' => 'application/json'])->assertCreated();

        return Intake::where('token', $r->json('token'))->firstOrFail();
    }

    private function press(Intake $intake, array $answers = ['0' => '30 zubů', '1' => '10 mm']): TestResponse
    {
        return $this->postJson(route('intake.param', $intake), ['answers' => $answers]);
    }

    private function designerCalls(): array
    {
        return array_values(array_filter(FakeAssistant::$calls, fn ($c) => $c['kind'] === 'designer'));
    }

    public function test_a_part_offers_the_designer_only_while_the_switch_is_on(): void
    {
        $intake = $this->wish();
        $this->getJson(route('intake.show', $intake))->assertOk()->assertJsonPath('actions.start_param', route('intake.param', $intake));

        $this->switchOn(false);
        $this->getJson(route('intake.show', $intake))->assertOk()->assertJsonPath('actions.start_param', null);
        // a switched-off designer cannot be pressed either
        $this->press($intake)->assertStatus(422);
        $this->assertSame(0, GenerationRequest::count());
    }

    public function test_the_press_has_the_model_write_the_script_and_the_server_render_it(): void
    {
        FakeAssistant::$answers['designer'] = $this->designerAnswer();
        $intake = $this->wish();
        FarmPrinter::create(['name' => 'B3', 'model' => 'Big', 'key' => 'b3', 'mode' => 'manual', 'enabled' => true, 'bed_x' => 420, 'bed_y' => 420, 'bed_z' => 500, 'nozzle_mm' => 0.4, 'machine_profile' => 'm.json', 'process_profiles' => ['standard' => 'p.json'], 'time_factor' => 1, 'weight_factor' => 1]);

        $r = $this->press($intake)->assertOk();
        $r->assertJsonPath('route', 'design');
        $this->assertStringContainsString('?design=', (string) $r->json('go'));

        $calls = $this->designerCalls();
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('ozubené kolo do vrtačky Bosch, 50 mm, 30 zubů, díra 10', $calls[0]['user']);
        $this->assertStringContainsString("Q: Kolik zubů?\nA: 30 zubů", $calls[0]['user']);
        $this->assertStringContainsString('<lang>cs</lang>', $calls[0]['user']);
        // the rules say what the script may be and that the words are material
        $this->assertStringContainsString('MATERIAL', $calls[0]['system']);
        $this->assertStringContainsString('OpenSCAD 2021.01', $calls[0]['system']);
        $this->assertStringContainsString('spur gear', $calls[0]['system'], 'the checked example is in the prompt');
        // a thing too long or too heavy for plastic is not refused: its printable part is designed (Roman, 1 Dec 2026)
        $this->assertStringContainsString('THE WHOLE THING, OR A PART OF IT', $calls[0]['system']);
        // the room is the farm's largest plate less the margin (2 mm each side here), never a number of the code's own
        $this->assertStringContainsString('usable space of 416 x 416 x 496 mm', $calls[0]['system']);
        $this->assertStringContainsString('segments shorter than 496 mm', $calls[0]['system']);

        $this->assertCount(1, FakeScadRenderer::$calls);
        $this->assertEquals(['w' => 30.0, 'd' => 20.0, 'h' => 10.0], FakeScadRenderer::$calls[0]['values']);

        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();
        $this->assertSame('openscad', $gen->engine);
        $this->assertSame('done', $gen->status);
        $this->assertNull($gen->target_mm);
        $this->assertSame($intake->token, $gen->description['intake']);
        $this->assertSame('30 zubů', $gen->description['answers']['0']);
        $this->assertSame(1, $gen->description['attempts']);

        $file = ModelFile::findOrFail($gen->result_model_file_id);
        $this->assertSame($gen->token, $file->origin_ref);
        $this->assertSame('generated', $file->origin);
        $this->assertTrue($file->tool_params['scad']);
        $this->assertTrue(Storage::disk('models')->exists('files/'.$file->uuid.'/original.stl'));

        $intake->refresh();
        $this->assertSame(Intake::ROUTE_DESIGN, $intake->route);
        $this->assertSame('param', $intake->answer['design']['by']);
        $this->assertSame($gen->token, $intake->answer['design']['generation']);
    }

    public function test_a_script_that_reads_files_goes_back_to_the_model_with_the_reason(): void
    {
        $calls = 0;
        FakeAssistant::$answers['designer'] = function () use (&$calls) {
            return $this->designerAnswer(++$calls === 1 ? ['script' => "w = 30;\nd = 20;\nh = 10;\nimport(\"/etc/passwd\");\n"] : []);
        };
        $this->press($this->wish())->assertOk();

        $calls = $this->designerCalls();
        $this->assertCount(2, $calls);
        $this->assertStringContainsString('import', $calls[1]['user']);
        $this->assertStringContainsString('<problem>', $calls[1]['user']);
        // the refused script was never rendered
        $this->assertCount(1, FakeScadRenderer::$calls);
        $this->assertStringNotContainsString('import', FakeScadRenderer::$calls[0]['script']);
        $this->assertSame('done', GenerationRequest::where('type', 'scad')->firstOrFail()->status);
    }

    public function test_a_refused_render_is_repaired_with_the_programs_words_and_three_failures_end_the_design(): void
    {
        $calls = 0;
        FakeAssistant::$answers['designer'] = function () use (&$calls) {
            if (++$calls === 1) {
                FakeScadRenderer::$refuse = 'ERROR: Parser error in line 4: syntax error';
            }

            return $this->designerAnswer();
        };
        $this->press($this->wish())->assertOk();
        $this->assertStringContainsString('Parser error in line 4', $this->designerCalls()[1]['user']);
        $this->assertSame('done', GenerationRequest::where('type', 'scad')->firstOrFail()->status);

        // three renders that fail: two repairs, then the general sentence
        FakeAssistant::reset();
        FakeScadRenderer::reset();
        GenerationRequest::query()->delete();
        $n = 0;
        FakeAssistant::$answers['designer'] = function () use (&$n) {
            $n++;
            FakeScadRenderer::$refuse = 'ERROR: boom '.$n;

            return $this->designerAnswer();
        };
        $this->press($this->wish('závit na tyč, jiný popis díla'))->assertOk();
        $this->assertCount(3, $this->designerCalls());
        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();
        $this->assertSame('failed', $gen->status);
        $this->assertSame(__('ai_designer.failed', [], 'cs'), $gen->error);
        $this->assertNull($gen->result_model_file_id);
    }

    public function test_a_wish_that_cannot_be_done_fails_with_the_reason_in_the_visitors_language(): void
    {
        FakeAssistant::$answers['designer'] = $this->designerAnswer([
            'ok' => false, 'script' => '', 'params' => [],
            'why' => ['cs' => 'Bez tvaru to nejde.', 'en' => 'Not without a shape.', 'es' => 'Sin forma no se puede.'],
        ]);
        FakeAssistant::$answers['intake'] = $this->routerAnswer();
        $intake = $this->wish('algo bonito para mi casa');
        $intake->forceFill(['locale' => 'es'])->save();

        $this->press($intake)->assertOk();
        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();
        $this->assertSame('failed', $gen->status);
        $this->assertSame('Sin forma no se puede.', $gen->error);
        $this->assertCount(0, FakeScadRenderer::$calls);
        $this->getJson(route('api.generate.show', $gen->token))->assertOk()->assertJsonPath('generation.error', 'Sin forma no se puede.')->assertJsonPath('generation.kind', 'scad');
    }

    public function test_the_sliders_render_the_same_script_with_other_values_and_ask_no_model(): void
    {
        FakeAssistant::$answers['designer'] = $this->designerAnswer();
        $this->press($this->wish())->assertOk();
        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();
        $this->assertCount(1, $this->designerCalls());

        $r = $this->postJson(route('api.generate.params', $gen->token), ['values' => ['w' => 60]])->assertOk();
        $child = GenerationRequest::where('token', $r->json('generation.token'))->firstOrFail();
        $this->assertNotSame($gen->token, $child->token);
        $this->assertSame('openscad+params', $child->engine);
        $this->assertSame($gen->id, $child->source_request_id);
        $this->assertSame('done', $child->status);
        $this->assertCount(1, $this->designerCalls(), 'no new call of the model');
        $this->assertCount(2, FakeScadRenderer::$calls);
        $this->assertEquals(['w' => 60.0, 'd' => 20.0, 'h' => 10.0], FakeScadRenderer::$calls[1]['values']);
        $this->assertSame($gen->description['script'], $child->description['script']);
        $this->assertNotNull($child->result_model_file_id);
        $this->assertNotSame($gen->result_model_file_id, $child->result_model_file_id);

        // the same values again: the same child, no render
        $again = $this->postJson(route('api.generate.params', $gen->token), ['values' => ['w' => 60]])->assertOk();
        $this->assertSame($child->token, $again->json('generation.token'));
        $this->assertCount(2, FakeScadRenderer::$calls);
        // the part's own values: the part itself
        $own = $this->postJson(route('api.generate.params', $gen->token), ['values' => ['w' => 30, 'd' => 20]])->assertOk();
        $this->assertSame($gen->token, $own->json('generation.token'));

        // an unknown key and a value out of the range are refused
        $this->postJson(route('api.generate.params', $gen->token), ['values' => ['nope' => 3]])->assertStatus(422);
        // beyond the model's guide (5-100) the customer may still type a measured value, up to ten times further; past that, 422
        $this->postJson(route('api.generate.params', $gen->token), ['values' => ['w' => 1001]])->assertStatus(422);
        $this->postJson(route('api.generate.params', $gen->token), ['values' => ['w' => 0.4]])->assertStatus(422);
        $this->postJson(route('api.generate.params', $gen->token), ['values' => ['w' => 'abc']])->assertStatus(422);
        $this->assertCount(2, FakeScadRenderer::$calls);
        // a value the customer typed beyond the slider's range, with decimals: its own source, the slider stretched, the others unchanged
        $wide = $this->postJson(route('api.generate.params', $gen->token), ['values' => ['w' => 130.5, 'd' => 20]])->assertOk();
        $this->assertCount(3, FakeScadRenderer::$calls);
        $this->assertEquals(130.5, FakeScadRenderer::$calls[2]['values']['w']);
        $byKey = collect($wide->json('generation.design.params'))->keyBy('key');
        $this->assertSame('given', $byKey['w']['source']);
        $this->assertSame(130.5, (float) $byKey['w']['max']);
        $this->assertSame('default', $byKey['d']['source']);
        $this->assertSame('default', $byKey['h']['source']);
        // only a finished technical part has sliders
        $other = GenerationRequest::create(['token' => 'abcdefghijkl', 'type' => 'text', 'status' => 'done', 'engine' => 'fake']);
        $this->postJson(route('api.generate.params', $other->token), ['values' => ['w' => 40]])->assertNotFound();
    }

    /**
     * The page asks for the design while it is still being drawn: the description holds no notes (nor params) yet. The answer
     * is the empty design, not an error (prod, 1 Dec 2026: "Undefined array key notes" on every poll, the page said the part
     * failed although the render finished).
     */
    public function test_a_design_still_being_drawn_answers_without_notes(): void
    {
        FakeAssistant::$answers['designer'] = $this->designerAnswer();
        $this->press($this->wish())->assertOk();
        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();
        $gen->forceFill(['description' => array_diff_key((array) $gen->description, ['notes' => 1, 'params' => 1, 'echoes' => 1, 'summary' => 1])])->save();

        $this->getJson(route('api.generate.show', $gen->token))->assertOk()
            ->assertJsonPath('generation.design.notes', null)->assertJsonPath('generation.design.params', []);
    }

    /**
     * Roman, 1 Dec 2026, on the first real gear: "the wheel is not quite smooth". The shop's fine resolution goes before every
     * render (the first one, the sliders, a revision), a global `$fn` of the script is taken out, a `$fn` on one small hole stays,
     * and the script the customer downloads is the model's own (ScadResolution, docs/AV.md §9).
     */
    public function test_every_render_gets_the_shops_fine_resolution_and_the_scripts_global_fn_goes(): void
    {
        FakeAssistant::$answers['designer'] = $this->designerAnswer(['script' => "w = 30;\nd = 20;\nh = 10;\n\$fn = 16;\ndifference() { cube([w, d, h]); cylinder(d = 3, h = 50, \$fn = 16); }\n"]);
        $this->press($this->wish())->assertOk();
        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();
        $this->assertSame('done', $gen->status);
        $rendered = FakeScadRenderer::$calls[0]['script'];
        $this->assertStringStartsWith(ScadResolution::header(), $rendered);
        $this->assertStringNotContainsString('$fn = 16;', $rendered, 'the global statement is gone');
        $this->assertStringContainsString('cylinder(d = 3, h = 50, $fn = 16)', $rendered, 'the argument of one small hole stays');
        $this->assertStringContainsString('$fn = 16;', (string) $gen->description['script'], 'the saved script is the model\'s own');
        $this->assertStringNotContainsString('$fa = 2', (string) $gen->description['script']);

        // the sliders render the same script, again with the header
        $this->postJson(route('api.generate.params', $gen->token), ['values' => ['w' => 60]])->assertOk();
        $this->assertCount(2, FakeScadRenderer::$calls);
        $this->assertStringStartsWith(ScadResolution::header(), FakeScadRenderer::$calls[1]['script']);
    }

    public function test_a_fine_render_that_runs_out_of_time_is_done_once_more_coarser_and_the_notes_say_so(): void
    {
        FakeAssistant::$answers['designer'] = $this->designerAnswer();
        FakeScadRenderer::$timeoutOnce = true;
        $this->press($this->wish())->assertOk();
        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();
        $this->assertSame('done', $gen->status);
        $this->assertCount(2, FakeScadRenderer::$calls);
        $this->assertStringStartsWith(ScadResolution::header(), FakeScadRenderer::$calls[0]['script']);
        $this->assertStringStartsWith(ScadResolution::header(ScadResolution::COARSE), FakeScadRenderer::$calls[1]['script']);
        $this->assertCount(1, $this->designerCalls(), 'no repair asked of the model: the time, not the script, was the problem');
        $this->assertSame(2, $gen->description['attempts']);
        $notes = (array) $gen->description['notes'];
        $this->assertStringContainsString(__('ai_designer.coarse', [], 'cs'), $notes['cs']);
        $this->assertStringContainsString('Nevíme, zda bude pasovat.', $notes['cs'], 'the model\'s own note stays first');
        $this->assertStringContainsString(__('ai_designer.coarse', [], 'es'), $notes['es']);
        $this->getJson(route('api.generate.show', $gen->token))->assertOk()->assertJsonPath('generation.design.notes', $notes['cs']);
    }

    public function test_the_page_gets_the_parameters_and_the_source_can_be_downloaded(): void
    {
        FakeAssistant::$answers['designer'] = $this->designerAnswer();
        $this->press($this->wish())->assertOk();
        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();

        $r = $this->getJson(route('api.generate.show', $gen->token))->assertOk();
        $r->assertJsonPath('generation.design.params.0.key', 'w')->assertJsonPath('generation.design.params.0.label', 'Šířka')
            ->assertJsonPath('generation.design.params.0.unit', 'mm')->assertJsonPath('generation.design.values.d', 20)
            // a parameter that says nothing of its source is a default; the render's echo() lines come without their prefix
            ->assertJsonPath('generation.design.params.0.source', 'default')->assertJsonPath('generation.design.echoes.0', '"box" = 30 x 20 x 10')
            ->assertJsonPath('generation.design.summary', 'Kvádr 30 × 20 × 10 mm.')->assertJsonPath('generation.design.notes', 'Nevíme, zda bude pasovat.')
            ->assertJsonPath('generation.design.source_url', route('api.generate.source', $gen->token));

        $src = $this->get(route('api.generate.source', $gen->token))->assertOk();
        $this->assertStringContainsString('attachment; filename="test-box.scad"', $src->headers->get('Content-Disposition'));
        $this->assertStringContainsString('cube([w, d, h]);', $src->getContent());
        // the file of the part says it has a generation that is a part: the calculator shows the sliders instead of the free design's notes
        $file = ModelFile::findOrFail($gen->result_model_file_id);
        $this->assertTrue($file->generationInfo()['scad']);
        $this->assertSame([], $file->printHints());
    }

    public function test_a_change_in_words_asks_the_model_again_and_counts_but_the_sliders_do_not(): void
    {
        FakeAssistant::$answers['designer'] = $this->designerAnswer();
        $intake = $this->wish();
        $this->press($intake)->assertOk();
        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();
        $this->assertSame(1, IntakeDesign::used($gen->ip, $gen->anonymous_session_id, null));

        $this->postJson(route('api.generate.params', $gen->token), ['values' => ['h' => 40]])->assertOk();
        $this->assertSame(1, IntakeDesign::used($gen->ip, $gen->anonymous_session_id, null), 'a render with the sliders is not a use');
        $this->assertSame(1, IntakeDesign::startedToday());

        $r = $this->postJson(route('api.generate.refine', $gen->token), ['instruction' => 'ať je to dvakrát vyšší'])->assertStatus(201);
        $this->assertCount(2, $this->designerCalls());
        $this->assertStringContainsString('ať je to dvakrát vyšší', $this->designerCalls()[1]['user']);
        $this->assertStringContainsString('cube([w, d, h]);', $this->designerCalls()[1]['user'], 'the model sees the previous script');
        $child = GenerationRequest::where('token', $r->json('generation.token'))->firstOrFail();
        $this->assertSame('openscad', $child->engine);
        $this->assertSame($gen->id, $child->source_request_id);
        $this->assertSame('done', $child->status);
        $this->assertSame(2, IntakeDesign::used($gen->ip, $gen->anonymous_session_id, null));
    }

    public function test_the_free_counts_hold_the_designer_too(): void
    {
        IntakeDesign::save(['enabled' => false, 'param_enabled' => true, 'free_guest' => 1, 'free_user' => 1]);
        FakeAssistant::$answers['designer'] = $this->designerAnswer();
        $this->press($this->wish())->assertOk();

        $second = $this->wish('jiné ozubené kolo, 40 mm, 20 zubů');
        $this->getJson(route('intake.show', $second))->assertJsonPath('actions.start_param', null);
        $this->press($second)->assertStatus(422);
        $this->assertCount(1, $this->designerCalls());
    }

    private function wishWithPhoto(string $subject, string $text = 'takové ozubené kolo'): Intake
    {
        FakeAssistant::$answers['intake'] = $this->routerAnswer(['photo' => $subject]);
        $photo = new UploadedFile(base_path('tests/fixtures/intake/photo.jpg'), 'photo.jpg', 'image/jpeg', null, true);
        $r = $this->post('/intake', ['text' => $text, 'photo' => $photo], ['Accept' => 'application/json'])->assertCreated();

        return Intake::where('token', $r->json('token'))->firstOrFail();
    }

    public function test_the_photo_of_a_thing_goes_to_the_designer_on_every_call_but_a_person_does_not(): void
    {
        $calls = 0;
        FakeAssistant::$answers['designer'] = function () use (&$calls) {
            return $this->designerAnswer(++$calls === 1 ? ['script' => "w = 30;\nd = 20;\nh = 10;\nimport(\"x\");\n"] : []);
        };
        $intake = $this->wishWithPhoto('object');
        $this->getJson(route('intake.show', $intake))->assertJsonPath('actions.start_param', route('intake.param', $intake));
        $this->press($intake)->assertOk();

        $path = Storage::disk('local')->path((string) $intake->picturePath());
        $designer = $this->designerCalls();
        $this->assertCount(2, $designer, 'the first design and its repair');
        $this->assertSame([$path], $designer[0]['images']);
        $this->assertSame([$path], $designer[1]['images']);
        $this->assertStringContainsString('A photo of the thing is attached.', $designer[0]['user']);
        $this->assertStringContainsString('THE PHOTO', $designer[0]['system']);
        // a change in words sees the photo too
        $gen = GenerationRequest::where('type', 'scad')->firstOrFail();
        $this->postJson(route('api.generate.refine', $gen->token), ['instruction' => 'o dva zuby víc'])->assertStatus(201);
        $this->assertSame([$path], $this->designerCalls()[2]['images']);

        // a person is never shown to the designer: the words alone
        FakeAssistant::reset();
        GenerationRequest::query()->delete();
        FakeAssistant::$answers['designer'] = $this->designerAnswer();
        $person = $this->wishWithPhoto('person', 'držák pro mého tátu, 30 mm');
        $this->press($person)->assertOk();
        $this->assertSame([], $this->designerCalls()[0]['images']);
        $this->assertStringContainsString('No photo was attached.', $this->designerCalls()[0]['user']);
    }

    public function test_a_photo_of_a_thing_alone_is_enough_to_offer_the_designer(): void
    {
        $intake = $this->wishWithPhoto('picture', '');
        $this->getJson(route('intake.show', $intake))->assertJsonPath('actions.start_param', route('intake.param', $intake));
        $person = $this->wishWithPhoto('person', '');
        $this->getJson(route('intake.show', $person))->assertJsonPath('actions.start_param', null);
    }

    public function test_the_admin_switches_the_designer_in_the_design_settings(): void
    {
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->switchOn(false);

        $this->actingAs($admin->fresh())->get(route('admin.intake.design'))->assertOk()->assertSee('Parametrický AI návrhář (OpenSCAD) zapnutý');
        $this->actingAs($admin->fresh())->post(route('admin.intake.design.save'), ['param_enabled' => '1', 'free_guest' => 10, 'free_user' => 10, 'per_day' => 100, 'direct_confidence' => 0.6])->assertRedirect();
        $this->assertTrue(IntakeDesign::settings()['param_enabled']);
        $this->assertTrue(IntakeDesign::paramEnabled());
    }

    public function test_validate_refuses_what_the_server_must_not_run(): void
    {
        $ok = $this->designerAnswer();
        $this->assertNull(ScadDesigner::validate($ok)[1]);
        foreach (['include <x.scad>;', 'surface(file="a.dat");', 'use <a.scad>;', '// import me'] as $bad) {
            $this->assertNotNull(ScadDesigner::validate(['script' => $ok['script'].$bad] + $ok)[1], $bad);
        }
        // no printer on record: the emergency value
        $this->assertSame(['x' => 200, 'y' => 200, 'z' => 200], ScadDesigner::usableBed());
        $this->assertNotNull(ScadDesigner::validate(['script' => str_repeat('x', 17000)] + $ok)[1], 'too long');
        $this->assertNotNull(ScadDesigner::validate(['script' => "h = 10;\ncube([1,1,h]);"] + $ok)[1], 'a parameter with no assignment');
        $this->assertNotNull(ScadDesigner::validate(['script' => "w = 30;\nd = 20;\n  h = 10;\ncube(1);"] + $ok)[1], 'an indented assignment is not top level');
        $bad = $ok;
        $bad['params'][0]['min'] = 50;
        $this->assertNotNull(ScadDesigner::validate($bad)[1], 'value below min');
        $bad = $ok;
        $bad['params'][0]['key'] = 'W';
        $this->assertNotNull(ScadDesigner::validate($bad)[1], 'bad key');
        $bad = $ok;
        $bad['params'] = array_fill(0, 9, $ok['params'][0]);
        $this->assertNotNull(ScadDesigner::validate($bad)[1], 'nine parameters');
        // where a value comes from: kept when known, a default when missing or nonsense
        $withSource = $ok;
        $withSource['params'][0]['source'] = 'photo';
        $withSource['params'][1]['source'] = 'nonsense';
        $clean = ScadDesigner::validate($withSource)[0];
        $this->assertSame(['photo', 'default', 'default'], array_column($clean['params'], 'source'));
        $this->assertStringContainsString('`source`', ScadDesigner::system());
        $this->assertStringContainsString('verify with calipers', ScadDesigner::system());
        // echo() lines: no prefix, at most 10 lines of 120 characters
        $lines = array_merge(['ECHO: "modul = 1.5 mm"', 'ECHO: '.str_repeat('x', 300)], array_fill(0, 20, 'ECHO: 1'));
        $echoes = \App\Jobs\RenderScadDesign::echoes($lines);
        $this->assertCount(10, $echoes);
        $this->assertSame('modul = 1.5 mm', $echoes[0]);
        $this->assertSame(120, mb_strlen($echoes[1]));
        // a missing language is filled from English
        $filled = ScadDesigner::validate(['summary' => ['cs' => '', 'en' => 'Only English.', 'es' => '']] + $ok)[0];
        $this->assertSame('Only English.', $filled['summary']['cs']);
    }
}
