<?php

namespace Tests\Feature;

use App\Domain\Generation\ModelNormalizer;
use App\Domain\Generation\PedestalChanger;
use App\Engines\Contracts\ImageRestyler;
use App\Engines\Contracts\MeshRepair;
use App\Engines\Contracts\ModelGenerator;
use App\Engines\DTO\GenerationOptions;
use App\Engines\DTO\GenerationStatus;
use App\Engines\Generator\TripoGenerator;
use App\Engines\Repair\PythonTool;
use App\Jobs\GenerateModel;
use App\Models\AiCall;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\AiUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * Tools → a pet figurine from a photo (/tools/pet-figurine): the figure tool with the looks and the bases of an animal.
 * One whole animal and no person in the photo, three styles (the cartoon one is two tasks of the generator), a base
 * that follows four paws and carries the name, the thinnest place measured, another base without a new generation.
 */
class PetFigurineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 20]);
        Storage::fake('models');
        Storage::fake('local');
    }

    private function vision(bool $ok, string $reason = ''): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => $ok, 'subject' => 'pet', 'reason' => $reason])]]])]);
    }

    private function make(array $more = [])
    {
        return $this->post('/api/generate', ['image' => UploadedFile::fake()->image('rex.jpg', 800, 600), 'kind' => 'pet', 'consent' => 1] + $more, ['Accept' => 'application/json']);
    }

    private function python(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    public function test_the_page_shows_its_steps_tips_and_styles_in_three_languages(): void
    {
        foreach (['cs' => '/tools/pet-figurine', 'en' => '/en/tools/pet-figurine', 'es' => '/es/tools/pet-figurine'] as $lang => $path) {
            app()->setLocale($lang);
            $page = $this->get($path)->assertOk();
            $page->assertSee(__('tools.pet.title'))->assertSee(__('pet.lead'))->assertSee('data-module="figure"', false)->assertSee('name="kind" value="pet"', false);
            foreach (['toolpage.section.photo', 'toolpage.section.style', 'toolpage.section.base', 'pet.howto.body', 'pet.howto.alone', 'pet.style.realistic', 'pet.style.miniature', 'pet.style.cartoon',
                'pet.roughness.hint', 'pet.base.oval', 'pet.base.round', 'pet.base.plaque', 'pet.name', 'pet.consent', 'pet.privacy', 'pet.submit', 'pet.wait', 'pet.rebase'] as $key) {
                $this->assertNotSame($key, __($key), $lang.' '.$key);
                $page->assertSee(__($key));
            }
            // no key is shown instead of a text, and the script gets the pet's own words under the keys it asks for
            $this->assertDoesNotMatchRegularExpression('/>\s*(pet|figure|tools|toolpage)\.[a-z_.]+\s*</', $page->getContent(), $lang);
            $page->assertSee('"figure.thin"', false)->assertSee('"figure.rejected.person"', false)->assertSee('"figure.back"', false);
            // every photo can be taken away again, as on the figure's page
            foreach (['front', 'left', 'back', 'right'] as $view) {
                $page->assertSee('data-view-remove="'.$view.'"', false);
            }
        }
        app()->setLocale('cs');
        // the styles of a pet are not the bust's finishes; "no base" is one of its four bases since 17 Oct 2026 (Roman)
        $html = $this->get('/tools/pet-figurine')->getContent();
        $this->assertStringNotContainsString('value="socle"', $html);
        $this->assertSame(1, substr_count($html, 'name="pedestal" value="none"'));
        $this->assertStringContainsString('placeholder="'.__('pet.name_ph').'"', $html);
        // the catalogue and the search know it
        $this->get('/tools')->assertOk()->assertSee(route('tools.pet'), false)->assertSee(__('tools.pet.title'));
        foreach (['cs', 'en', 'es'] as $lang) {
            $this->assertNotEmpty(trans('tools.words.pet', [], $lang));
            $this->assertCount(6, trans('tools_seo/pet.faq', [], $lang), $lang);
        }
        // a generator that cannot redraw a photo offers no cartoon, instead of a button that would answer with the realistic one
        config(['engines.generator' => 'null']);
        app()->forgetInstance(ModelGenerator::class);
        $this->get('/tools/pet-figurine')->assertOk()->assertSee(__('figure.unavailable'))->assertDontSee('value="cartoon"', false);
    }

    public function test_a_pet_is_generated_named_and_its_photo_forgotten(): void
    {
        $this->python();
        $this->vision(true);
        // the consent is asked as for a figure
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('rex.jpg'), 'kind' => 'pet'], ['Accept' => 'application/json'])->assertStatus(422);
        $this->make(['style' => 'clay'])->assertStatus(422);
        $this->assertSame(0, GenerationRequest::count());

        $r = $this->make(['target_mm' => 100, 'pedestal' => 'oval', 'pedestal_name' => 'Rex'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $req = GenerationRequest::firstOrFail();
        $this->assertSame(['pet', 'pet figurine', 'realistic', 'oval', 'Rex'], [$req->description['kind'], $req->description['name_en'], $req->description['style'], $req->description['pedestal'], $req->description['pedestal_name']]);
        $this->assertNotEmpty($req->description['consent_at']);
        $this->assertNull($req->image_path);
        $this->assertSame([], Storage::disk('local')->allFiles('photos/figures'));
        // the name is geometry on the base, and the figure is as big as asked
        $this->assertSame(1, $req->description['engraved_lines']);
        $file = ModelFile::findOrFail($req->result_model_file_id);
        $this->assertSame('pet-figurine.stl', $file->original_name);
        $this->assertEqualsWithDelta(100.0, max($file->bbox['x'], $file->bbox['y'], $file->bbox['z']), 0.5);
        // what the page shows: the look, the base, the thinnest place and the limit it is held against
        $pet = $r->json('generation.file.generation.pet');
        $this->assertSame(['realistic', 'oval', 'Rex', PedestalChanger::PET_SAFE_MM], [$pet['style'], $pet['type'], $pet['name'], $pet['safe_mm']]);
        $this->assertGreaterThan(0, $pet['thinnest_mm']);
        // the calculator's base changer is the bust's: it is not offered for a pet
        $this->assertNull($r->json('generation.file.generation.pedestal'));

        // the page opened by the address of the figurine gets the same choices back
        $again = $this->getJson('/api/generate/'.$req->token)->assertOk();
        $this->assertSame(['kind' => 'pet', 'style' => 'realistic', 'pedestal' => 'oval', 'pedestal_name' => 'Rex'], $again->json('generation.options'));
        $this->assertSame(100, $again->json('generation.target_mm'));
        $this->get('/tools/pet-figurine?generation='.$req->token)->assertOk()->assertSee('id="figure-form"', false);
        $this->get('/?open='.$r->json('generation.file.uuid'))->assertOk();

        // a miniature stands on its disc whatever base was sent, and a base of a bust is no base of a pet
        $this->make(['style' => 'miniature', 'pedestal' => 'plaque', 'roughness' => 3])->assertCreated();
        $mini = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame(['miniature', 'round', 3], [$mini->description['style'], $mini->description['pedestal'], $mini->description['roughness']]);
        $this->make(['pedestal' => 'socle'])->assertCreated();
        $this->assertSame('plaque', GenerationRequest::latest('id')->firstOrFail()->description['pedestal']);
        // a figure keeps its own bases; the oval is one of them since 9 Dec 2026 (mesh_tool.oval_axes, docs/AF.md §11), a plinth of a pet is not
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg'), 'kind' => 'figure', 'consent' => 1, 'pedestal' => 'oval'], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame('oval', GenerationRequest::latest('id')->firstOrFail()->description['pedestal']);
    }

    public function test_the_plinth_with_the_name_on_its_front_is_what_the_page_opens_with(): void
    {
        $this->python();
        foreach (['cs' => '/tools/pet-figurine', 'en' => '/en/tools/pet-figurine'] as $lang => $path) {
            app()->setLocale($lang);
            $html = $this->get($path)->assertOk()->getContent();
            // the bases in the order shown: the plinth first and chosen, then the oval, the disc and none
            preg_match_all('/name="pedestal" value="(\w+)"([^>]*)>/', $html, $m, PREG_SET_ORDER);
            $this->assertSame(['plaque', 'oval', 'round', 'none'], array_column($m, 1), $lang);
            $this->assertSame([true, false, false, false], array_map(fn ($x) => str_contains($x[2], 'checked'), $m), $lang);
            // the name stands on the front unless said otherwise: "we choose" is still there for a figurine made before
            $this->assertMatchesRegularExpression('/<select name="name_side".*?<option value="front" selected>/s', $html);
            $this->assertMatchesRegularExpression('/<option value="auto"\s*>'.preg_quote(__('pet.name_side.auto'), '/').'<\/option>/', $html);
            // the name of the dialog in the viewer is the panel's field, found when it is typed in (the dialog comes later in the page)
            $this->assertStringContainsString('id="figure-drop-name"', $html);
            $this->assertStringNotContainsString("e.target?.id !== 'figure-drop-name'", $html, 'the mirror lives in figure.ts since 29 Nov 2026');
            $this->assertStringContainsString('name="pedestal_name"', $html);
            // the name stands under the choice of the base, not with the photo (Roman, 29 Nov 2026)
            $this->assertGreaterThan(strpos($html, 'name="pedestal" value="none"'), strpos($html, 'name="pedestal_name"'), $lang);
            $this->assertGreaterThan(strpos($html, 'id="base"'), strpos($html, 'name="pedestal_name"'), $lang);
            // leaving the miniature gives back the base it took, so going back is no change to apply
            $this->assertStringContainsString('beforeMini', $html);
        }
        // a request without a base gets the plinth, and one without a name is a sound model: no lettering, no error
        $this->vision(true);
        $this->make()->assertCreated();
        $req = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame('plaque', $req->description['pedestal']);
        $this->assertArrayNotHasKey('stand_error', $req->description);
        $this->assertArrayNotHasKey('text_error', $req->description);
        $this->assertArrayNotHasKey('engraved_lines', $req->description);
        $file = ModelFile::findOrFail($req->result_model_file_id);
        $this->assertGreaterThan(0, $file->size_bytes);
        // the name given and the side chosen by the page's default travel as they are
        $this->make(['pedestal_name' => 'Rex', 'name_side' => 'front'])->assertCreated();
        $named = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame(['plaque', 'Rex', 'front', 1], [$named->description['pedestal'], $named->description['pedestal_name'], $named->description['name_side'], $named->description['engraved_lines']]);
        // the figurine opened by its address brings the base it was made with
        $this->assertSame('plaque', $this->getJson('/api/generate/'.$named->token)->json('generation.options.pedestal'));
        $this->make(['pedestal' => 'oval'])->assertCreated();
        $this->assertSame('oval', $this->getJson('/api/generate/'.GenerationRequest::latest('id')->firstOrFail()->token)->json('generation.options.pedestal'));
    }

    public function test_the_photo_has_to_show_one_whole_animal_and_a_person_beside_it_is_fine(): void
    {
        // the first photo is refused, the second one (a bust) passes
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(['content' => [['type' => 'text', 'text' => json_encode(['ok' => false, 'subject' => 'pet', 'reason' => 'cropped'])]]])
            ->push(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'person', 'reason' => ''])]]])]);
        $this->make()->assertStatus(422)->assertJsonPath('error', 'photo_rejected')->assertJsonPath('reason', 'cropped');
        $this->assertSame(0, GenerationRequest::count());
        $this->assertSame([], Storage::disk('local')->allFiles('photos/figures'));
        $system = Http::recorded()[0][0]['system'];
        $this->assertStringContainsString('figurine of a PET', $system);
        // a person beside the animal is no reason to refuse any more: the photo is redrawn as the animal alone (15 Nov 2026)
        $this->assertStringNotContainsString('"person" when', $system);
        $this->assertStringContainsString('People in the picture are fine', $system);
        foreach (['no_animal', 'several', 'cropped'] as $reason) {
            $this->assertStringContainsString('"'.$reason.'"', $system);
            $this->assertNotSame('pet.rejected.'.$reason, __('pet.rejected.'.$reason));
        }
        // a figure or a bust is asked what it always was
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg'), 'kind' => 'bust', 'consent' => 1], ['Accept' => 'application/json'])->assertCreated();
        $this->assertStringNotContainsString('PET', collect(Http::recorded())->last()[0]['system']);
    }

    public function test_the_cartoon_is_the_photo_redrawn_and_then_a_model_of_the_picture(): void
    {
        $this->python();
        $this->vision(true);
        // the cheaper geometry of the smoothed figures is a switch now (off by default: see the end of the test)
        config(['ai.smooth_figures_standard' => true]);
        $this->make(['style' => 'cartoon', 'pedestal' => 'plaque', 'pedestal_name' => 'Micka', 'pedestal_dedication' => '2014–2026'])->assertCreated()->assertJsonPath('generation.status', 'done');
        $req = GenerationRequest::firstOrFail();
        // two tasks: the picture (5 credits) and the model in standard geometry (20), not the detailed one of a realistic figure
        $this->assertSame(['cartoon', 'model', 25], [$req->description['style'], $req->description['stage'], $req->cost_cents]);
        // the photo and the redrawn picture are both gone
        $this->assertNull($req->image_path);
        $this->assertSame([], Storage::disk('local')->allFiles('photos/figures'));
        $this->assertSame(['plaque', 2], [$req->description['pedestal'], $req->description['engraved_lines']]);
        // a miniature is made in standard geometry too, a realistic one as the generator is set up
        $this->make(['style' => 'miniature'])->assertCreated();
        $this->assertSame(20, GenerationRequest::latest('id')->firstOrFail()->cost_cents);
        $this->make()->assertCreated();
        $this->assertSame(0, GenerationRequest::latest('id')->firstOrFail()->cost_cents);
        // the sides are of no use to a cartoon: the model is made of the one redrawn picture
        $this->make(['style' => 'cartoon', 'image_left' => UploadedFile::fake()->image('left.jpg')])->assertCreated();
        $this->assertSame(25, GenerationRequest::latest('id')->firstOrFail()->cost_cents);
        $this->assertSame([], Storage::disk('local')->allFiles('photos/figures'));
        // a realistic pet from one photo can be cleaned first (always with Meshy): the picture (5) and the model of it
        config(['ai.clean_photo' => 'always', 'ai.smooth_figures_standard' => false]);
        $this->make()->assertCreated()->assertJsonPath('generation.status', 'done');
        $clean = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame(['realistic', 'model', 5], [$clean->description['style'], $clean->description['stage'], $clean->cost_cents]);
        $this->assertSame([], Storage::disk('local')->allFiles('photos/figures'));
        // a bust from one photo is cleaned the same way (the person alone), with its own wording
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg', 600, 800), 'kind' => 'bust', 'consent' => 1], ['Accept' => 'application/json'])->assertCreated();
        $bust = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame(['bust', 'model', 5], [$bust->description['kind'], $bust->description['stage'], $bust->cost_cents]);
        $this->assertStringContainsString('same person', GenerateModel::CLEAN_BUST_PROMPT);
        $this->assertStringNotContainsString('glasses', GenerateModel::CLEAN_BUST_PROMPT);
        // with more sides every side is cleaned with the same words (Roman, 8 Dec 2026: the sides went as they were sent and the
        // owner beside the dog became part of the figure): two pictures of 5 and the model of both clean sides (10 a side)
        $this->make(['image_left' => UploadedFile::fake()->image('left.jpg')])->assertCreated()->assertJsonPath('generation.status', 'done');
        $sides = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame(['model', 30], [$sides->description['stage'], $sides->cost_cents]);
        config(['ai.clean_photo' => 'auto']);
        // without the switch a miniature is made as the generator is set up, like the realistic figure
        config(['ai.smooth_figures_standard' => false]);
        $this->make(['style' => 'miniature'])->assertCreated();
        $this->assertSame(0, GenerationRequest::latest('id')->firstOrFail()->cost_cents);
    }

    public function test_the_generator_redraws_the_photo_and_makes_the_cheaper_geometry_when_asked(): void
    {
        Http::fake([
            'openapi.tripo3d.ai/v3/files' => Http::response(['code' => 0, 'data' => ['file_token' => 'file_pet']]),
            'openapi.tripo3d.ai/v3/generation/image-to-image' => Http::response(['code' => 0, 'data' => ['task_id' => 'task-img', 'status' => 'queued']]),
            'openapi.tripo3d.ai/v3/generation/image-to-model' => Http::response(['code' => 0, 'data' => ['task_id' => 'task-model', 'status' => 'queued']]),
            'openapi.tripo3d.ai/v3/tasks/task-img' => Http::sequence()
                ->push(['code' => 0, 'data' => ['status' => 'running', 'progress' => 40]])
                ->push(['code' => 0, 'data' => ['status' => 'success', 'progress' => 100, 'output' => ['generated_image_url' => 'https://tripo-data.example/cartoon.png?sig=1']]])
                ->push(['code' => 0, 'data' => ['status' => 'failed', 'progress' => 10]]),
            'tripo-data.example/*' => Http::response(str_repeat('P', 500)),
        ]);
        $photo = sys_get_temp_dir().'/mp_pet_'.uniqid().'.jpg';
        imagejpeg(imagecreatetruecolor(8, 8), $photo);
        $tripo = new TripoGenerator(['api_key' => 'tsk_test', 'base_url' => 'https://openapi.tripo3d.ai', 'model' => 'v3.1-20260211', 'face_limit' => 0, 'geometry_quality' => 'detailed', 'image_autofix' => true, 'work_dir' => sys_get_temp_dir().'/mp_tripo_pet']);
        $this->assertInstanceOf(ImageRestyler::class, $tripo);

        // the picture: Tripo's own image model, the prompt of the cartoon figure, five credits
        $drawn = $tripo->restyle($photo, GenerateModel::CARTOON_PROMPT);
        $this->assertSame(['task-img', 5], [$drawn->externalId, $drawn->meta['credits']]);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v3/generation/image-to-image') && $req['input'] === 'file_pet' && $req['model'] === 'seedream_v5'
            && str_contains($req['prompt'], 'thick sturdy legs') && ! isset($req['texture']));
        $this->assertSame(GenerationStatus::RUNNING, $tripo->pollImage($drawn)->state);
        $done = $tripo->pollImage($drawn);
        $this->assertSame(GenerationStatus::DONE, $done->state);
        $this->assertStringEndsWith('.png', (string) $done->previewPath);
        $this->assertSame(500, filesize((string) $done->previewPath));
        @unlink((string) $done->previewPath);
        $failed = $tripo->pollImage($drawn);
        $this->assertSame([GenerationStatus::FAILED, 'tripo_image_failed'], [$failed->state, $failed->error]);

        // the model: standard geometry when the figure is smoothed anyway (20 credits), else as the generator is set up (40);
        // no `style` is ever sent: V3 has none for a model, it only costs five credits more
        $plain = $tripo->fromImage($photo, null, new GenerationOptions(geometryQuality: 'standard'));
        $this->assertSame(20, $plain->meta['credits']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/v3/generation/image-to-model') && $req['geometry_quality'] === 'standard' && $req['enable_image_autofix'] === true && ! isset($req['style']));
        $fine = $tripo->fromImage($photo, null, new GenerationOptions);
        $this->assertSame(40, $fine->meta['credits']);
        // every task is recorded at its own price: 0.05, 0.20 and 0.40 dollars
        config(['ai.prices.usd_czk' => 20]);
        $this->assertSame(['tripo-image', 'tripo-standard', 'tripo'], AiCall::orderBy('id')->pluck('engine')->all());
        $this->assertSame([1.0, 4.0, 8.0], [AiUsage::cost('tripo-image', 0, 0), AiUsage::cost('tripo-standard', 0, 0), AiUsage::cost('tripo', 0, 0)]);
        @unlink($photo);
    }

    public function test_the_miniature_makes_thin_legs_printable_and_the_thinnest_place_is_told(): void
    {
        $this->python();
        $dir = sys_get_temp_dir().'/mp_pet_'.uniqid();
        File::ensureDirectoryExists($dir);
        // an "animal" on four legs 1.4 mm thick: what breaks off a print
        MeshFixtures::tableStl($dir.'/in.stl', 1.4);
        $n = app(ModelNormalizer::class);
        config(['engines.repair' => 'trimesh']);
        $check = app(MeshRepair::class);
        $font = ['pet' => true, 'pedestal' => 'round', 'name' => 'Rex'];

        $n->toPrintableStl($dir.'/in.stl', $dir.'/real.stl', 80, false, ['clean', 'pedestal', 'solid'], $font + ['style' => 'realistic']);
        $real = $n->report;
        $this->assertLessThan(PedestalChanger::PET_SAFE_MM, $real['thinnest_mm'], 'legs of 1.4 mm are told as they are');
        $this->assertGreaterThan(1.0, $real['thinnest_mm']);

        $started = microtime(true);
        $n->toPrintableStl($dir.'/in.stl', $dir.'/mini.stl', 80, false, ['clean', 'pedestal', 'solid'], $font + ['style' => 'miniature', 'roughness' => 2, 'source_out' => $dir.'/source.stl']);
        $mini = $n->report;
        $this->assertLessThan(20, microtime(true) - $started, 'the miniature of an 80 mm figure takes seconds');
        $this->assertTrue($mini['miniature']);
        $this->assertGreaterThanOrEqual(PedestalChanger::PET_SAFE_MM, $mini['thinnest_mm']);
        $this->assertGreaterThanOrEqual(0.8, $mini['grown_mm']);
        $this->assertSame($real['thinnest_mm'], $mini['thinnest_before_mm']);
        // one closed body on a disc no smaller than 40 mm, the name raised on it
        $this->assertSame(['round', 1], [$mini['pedestal'], $mini['engraved_lines']]);
        $this->assertGreaterThanOrEqual(40, $mini['base_mm'][0]);
        $solid = $check->check($dir.'/mini.stl');
        $this->assertTrue($solid->watertight);
        $this->assertSame(1, $solid->shells);
        $this->assertEqualsWithDelta(80.0, max($solid->bbox->x, $solid->bbox->y, $solid->bbox->z), 0.5);
        // more clay, thicker legs
        $n->toPrintableStl($dir.'/in.stl', $dir.'/mini3.stl', 80, false, ['clean', 'pedestal', 'solid'], $font + ['style' => 'miniature', 'roughness' => 3]);
        $this->assertGreaterThan($mini['grown_mm'], $n->report['grown_mm']);

        // another base under the figure that was kept (grown once, not twice): the oval follows the paws, the plinth is taller
        $n->toPrintableStl($dir.'/source.stl', $dir.'/oval.stl', 80, false, ['pedestal', 'solid'], ['pet' => true, 'pedestal' => 'oval']);
        $oval = $n->report;
        $this->assertSame('oval', $oval['pedestal']);
        $this->assertArrayNotHasKey('miniature', $oval);
        $this->assertEqualsWithDelta($mini['thinnest_mm'], $oval['thinnest_mm'], 0.6);
        $this->assertLessThan($mini['base_mm'][1], $oval['base_mm'][1], 'an oval base is narrower than the disc round the same paws');
        $n->toPrintableStl($dir.'/source.stl', $dir.'/plaque.stl', 80, false, ['pedestal', 'solid'], ['pet' => true, 'pedestal' => 'plaque', 'name' => 'Rex', 'dedication' => '2014–2026']);
        $this->assertSame(['plaque', 2], [$n->report['pedestal'], $n->report['engraved_lines']]);
        $this->assertGreaterThan($oval['pedestal_height'], $n->report['pedestal_height']);
        $this->assertTrue($check->check($dir.'/plaque.stl')->watertight);
        File::deleteDirectory($dir);
    }

    public function test_without_a_base_the_figure_stands_on_its_own_paws_cut_flat(): void
    {
        $this->python();
        $dir = sys_get_temp_dir().'/mp_pet_'.uniqid();
        File::ensureDirectoryExists($dir);
        MeshFixtures::tableStl($dir.'/in.stl', 4.0);
        $n = app(ModelNormalizer::class);
        config(['engines.repair' => 'trimesh']);
        $n->toPrintableStl($dir.'/in.stl', $dir.'/none.stl', 80, false, ['clean', 'pedestal', 'solid'], ['pet' => true, 'pedestal' => 'none', 'name' => 'Rex', 'style' => 'realistic']);
        $r = $n->report;
        // no base and no name on it: the soles cut flat by at most a millimetre, one closed body as tall as asked
        $this->assertSame('none', $r['pedestal']);
        $this->assertArrayNotHasKey('engraved_lines', $r);
        $this->assertArrayNotHasKey('stand_error', $r);
        $this->assertGreaterThan(0, $r['flat_cut_mm']);
        $this->assertLessThanOrEqual(1.0, $r['flat_cut_mm']);
        $this->assertSame(0.0, (float) $r['pedestal_height']);
        $solid = app(MeshRepair::class)->check($dir.'/none.stl');
        $this->assertTrue($solid->watertight);
        $this->assertSame(1, $solid->shells);
        $this->assertEqualsWithDelta(80.0, max($solid->bbox->x, $solid->bbox->y, $solid->bbox->z), 0.5);
        // the four soles lie in one plane: every vertex at the bottom is at z = 0
        $low = $this->lowest($dir.'/none.stl');
        $this->assertGreaterThanOrEqual(12, $low, 'four flat soles, not four points');
        // the page offers it, with what it means
        $this->get('/tools/pet-figurine')->assertSee('value="none"', false)->assertSee(__('pet.base.none'))->assertSee(__('pet.base.none.hint'));
        File::deleteDirectory($dir);
    }

    public function test_paws_that_stood_on_a_step_get_a_step_and_the_figure_does_not_tip_over(): void
    {
        // Roman, 26 Nov 2026: a dog with its front paws on a box in the photo came out with them in the air, the plinth
        // under the hind paws only, and the figure fell over
        $this->python();
        $dir = sys_get_temp_dir().'/mp_pet_'.uniqid();
        File::ensureDirectoryExists($dir);
        MeshFixtures::tableStl($dir.'/level.stl', 4.0);
        MeshFixtures::tableStl($dir.'/in.stl', 4.0, 8.0);
        $n = app(ModelNormalizer::class);
        config(['engines.repair' => 'trimesh']);
        $extras = ['pet' => true, 'pedestal' => 'plaque', 'name' => 'Rex', 'name_side' => 'front', 'parts' => true];

        // four paws on the ground: nothing changes
        $n->toPrintableStl($dir.'/level.stl', $dir.'/level_out.stl', 80, false, ['clean', 'pedestal', 'solid'], $extras);
        $this->assertArrayNotHasKey('tipping', $n->report);
        $this->assertArrayNotHasKey('risers', $n->glbFit() ?? []);

        $n->toPrintableStl($dir.'/in.stl', $dir.'/out.stl', 80, false, ['clean', 'pedestal', 'solid'], $extras);
        $r = $n->report;
        $this->assertArrayNotHasKey('stand_error', $r);
        $this->assertTrue($r['tipping']);
        $this->assertSame(1, $r['steps'], 'both raised paws stand on one step');
        // the plinth reaches from the hind paws to the front ones (the table is 80 mm long, its legs 64 mm apart)
        $this->assertGreaterThan(64, $r['base_mm'][0]);
        // the step is as high as the paws stood above the others, and the browser draws it as the base
        $fit = $n->glbFit();
        $this->assertCount(1, $fit['risers']);
        [$x0, , $x1, , $top] = $fit['risers'][0];
        $scale = (float) $r['figure_scale'];
        $this->assertEqualsWithDelta($fit['base_top_z'] + 8.0 * $scale, $top, 0.6);
        $this->assertGreaterThan(40, $x0, 'under the raised legs, not the others');
        // one closed body, its base and step in the colour of the base
        $solid = app(MeshRepair::class)->check($dir.'/out.stl');
        $this->assertTrue($solid->watertight);
        $this->assertSame(1, $solid->shells);
        [$onStep, $asBase] = $this->stepFaces($dir.'/out.stl', $r['parts']['file'], $fit['risers'][0], (float) $fit['base_top_z']);
        $this->assertGreaterThan(8, $onStep);
        $this->assertSame($onStep, $asBase, 'every face of the step prints in the colour of the base');
        File::deleteDirectory($dir);
    }

    /** Faces of a binary STL inside the step [x0, y0, x1, y1, top] above the base top, and how many of them the parts file calls the base. */
    private function stepFaces(string $stl, string $parts, array $step, float $baseTop): array
    {
        [$x0, $y0, $x1, $y1, $top] = $step;
        $data = (string) file_get_contents($stl);
        $kind = (string) file_get_contents($parts);
        $n = unpack('V', substr($data, 80, 4))[1];
        $on = $base = 0;
        for ($i = 0; $i < $n; $i++) {
            $t = unpack('f12', substr($data, 84 + $i * 50, 48));
            [$cx, $cy, $cz] = [($t[4] + $t[7] + $t[10]) / 3, ($t[5] + $t[8] + $t[11]) / 3, ($t[6] + $t[9] + $t[12]) / 3];
            if ($cx >= $x0 && $cx <= $x1 && $cy >= $y0 && $cy <= $y1 && $cz > $baseTop + 0.5 && $cz < $top - 0.5) {
                $on++;
                $base += ord($kind[$i]) === 1 ? 1 : 0;
            }
        }

        return [$on, $base];
    }

    /** How many corners of a binary STL lie on its lowest plane (within 0.01 mm). */
    private function lowest(string $stl): int
    {
        $data = (string) file_get_contents($stl);
        $n = unpack('V', substr($data, 80, 4))[1];
        $z = [];
        for ($i = 0; $i < $n; $i++) {
            $tri = unpack('f12', substr($data, 84 + $i * 50, 48));
            $z[] = $tri[6];
            $z[] = $tri[9];
            $z[] = $tri[12];
        }
        $min = min($z);

        return count(array_filter($z, fn ($v) => $v <= $min + 0.01));
    }

    public function test_the_base_and_the_name_change_without_a_new_generation(): void
    {
        $this->python();
        $this->vision(true);
        $uuid = $this->make(['pedestal' => 'oval', 'pedestal_name' => 'Rex'])->assertCreated()->json('generation.file.uuid');
        $this->assertSame(1, GenerationRequest::count());
        // a base of a bust is refused, a base of a pet makes a new file of the same generation
        $this->postJson('/api/files/'.$uuid.'/pedestal', ['type' => 'socle'])->assertStatus(422);
        $new = $this->postJson('/api/files/'.$uuid.'/pedestal', ['type' => 'plaque', 'name' => 'Bety', 'dedication' => '2020'])->assertCreated();
        $this->assertNotSame($uuid, $new->json('file.uuid'));
        $this->assertSame(1, GenerationRequest::count());
        $pet = $new->json('file.generation.pet');
        $this->assertSame(['realistic', 'plaque', 'Bety', '2020'], [$pet['style'], $pet['type'], $pet['name'], $pet['dedication']]);
        $this->assertGreaterThan(0, $pet['thinnest_mm']);
        $file = ModelFile::where('uuid', $new->json('file.uuid'))->firstOrFail();
        $this->assertSame('plaque', $file->tool_params['pedestal']);
        // and again from the new file: the figure is kept beside every one of them
        $this->postJson('/api/files/'.$new->json('file.uuid').'/pedestal', ['type' => 'round', 'name' => ''])->assertCreated()->assertJsonPath('file.generation.pet.type', 'round')->assertJsonPath('file.generation.pet.name', '');
        // a figure is still changed the way it was, and takes no name side of a pet; the oval is a figure's base too since 9 Dec 2026
        $figure = $this->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg'), 'kind' => 'figure', 'consent' => 1], ['Accept' => 'application/json'])->assertCreated()->json('generation.file.uuid');
        $this->postJson('/api/files/'.$figure.'/pedestal', ['type' => 'pyramid'])->assertStatus(422);
        $this->postJson('/api/files/'.$figure.'/pedestal', ['type' => 'oval'])->assertCreated()->assertJsonPath('file.generation.pedestal.type', 'oval')->assertJsonPath('file.generation.pet', null);
        $this->postJson('/api/files/'.$figure.'/pedestal', ['type' => 'square'])->assertCreated()->assertJsonPath('file.generation.pedestal.type', 'square')->assertJsonPath('file.generation.pet', null);
    }

    public function test_a_hidden_tool_makes_nothing_for_a_visitor(): void
    {
        $this->vision(true);
        config(['tools.pet.available' => false]);
        $this->get('/tools/pet-figurine')->assertNotFound();
        $this->make()->assertNotFound();
        $this->assertSame(0, GenerationRequest::count());
        // the figure beside it is not touched by the switch
        $this->post('/api/generate', ['image' => UploadedFile::fake()->image('me.jpg'), 'kind' => 'figure', 'consent' => 1], ['Accept' => 'application/json'])->assertCreated();
        // an admin tries the hidden tool out
        $admin = User::factory()->create();
        $admin->setRole(User::ROLE_ADMIN, true);
        $this->actingAs($admin)->get('/tools/pet-figurine')->assertOk();
        $this->actingAs($admin)->post('/api/generate', ['image' => UploadedFile::fake()->image('rex.jpg'), 'kind' => 'pet', 'consent' => 1], ['Accept' => 'application/json'])->assertCreated();
    }
}
