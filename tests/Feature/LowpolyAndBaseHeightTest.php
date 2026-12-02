<?php

namespace Tests\Feature;

use App\Domain\Generation\ModelNormalizer;
use App\Domain\Generation\PedestalChanger;
use App\Domain\Tools\ModelPainter;
use App\Engines\Contracts\MeshRepair;
use App\Engines\Repair\PythonTool;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * The faceted (low-poly) look of a pet, a bust and a figure, the height of the base the customer sets, and the rule of stability
 * that makes a base larger when the paws alone would let a tall figure tip over (docs/X.md, docs/AF.md). Real Python on small
 * meshes made here; the generator is the fake one.
 */
class LowpolyAndBaseHeightTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'ai.anthropic.api_key' => 'k', 'ai.daily_limits.generate_guest' => 40, 'engines.repair' => 'trimesh']);
        Storage::fake('models');
        Storage::fake('local');
        $this->dir = sys_get_temp_dir().'/mp_lowpoly_'.uniqid();
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function python(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    private function vision(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['ok' => true, 'subject' => 'pet', 'reason' => ''])]]])]);
    }

    private function trianglesOf(string $stl): int
    {
        return (int) unpack('V', substr((string) file_get_contents($stl), 80, 4))[1];
    }

    private function normalize(string $in, string $out, float $target, array $options, array $extras): array
    {
        $n = app(ModelNormalizer::class);
        $n->toPrintableStl($in, $out, $target, false, $options, $extras);

        return $n->report;
    }

    public function test_a_faceted_pet_has_about_the_facets_asked_for_and_stays_one_closed_body(): void
    {
        $this->python();
        MeshFixtures::pawedCylinderStl($this->dir.'/in.stl');
        $check = app(MeshRepair::class);
        $options = ['clean', 'pedestal', 'solid'];

        $smooth = $this->normalize($this->dir.'/in.stl', $this->dir.'/smooth.stl', 150, $options, ['pet' => true, 'pedestal' => 'plaque', 'name' => 'Rex', 'style' => 'realistic', 'source_out' => $this->dir.'/smooth_src.stl']);
        $this->assertArrayNotHasKey('lowpoly_faces', $smooth);
        $smoothFaces = $this->trianglesOf($this->dir.'/smooth_src.stl');

        $started = microtime(true);
        $r = $this->normalize($this->dir.'/in.stl', $this->dir.'/low.stl', 150, $options, ['pet' => true, 'pedestal' => 'plaque', 'name' => 'Rex', 'style' => 'lowpoly', 'faces' => 700, 'parts' => true, 'source_out' => $this->dir.'/low_src.stl']);
        $seconds = microtime(true) - $started;
        $this->assertLessThan(120, $seconds);
        $this->assertArrayNotHasKey('lowpoly_error', $r);
        $this->assertEqualsWithDelta(700, $r['lowpoly_faces'], 700 * 0.3);
        // the figure kept beside the model is the faceted one, and the count in the note is its own
        $stored = $this->trianglesOf($this->dir.'/low_src.stl');
        $this->assertSame($r['lowpoly_faces'], $stored);
        $this->assertLessThan($smoothFaces, $stored);
        $this->assertEqualsWithDelta(700, $stored, 700 * 0.3);
        $this->assertLessThan(3.0, abs($r['lowpoly_volume_pct']));
        // the whole model (figure, base, name) is closed and in one piece
        $solid = $check->check($this->dir.'/low.stl');
        $this->assertTrue($solid->watertight);
        $this->assertSame(1, $solid->shells);
        $this->assertSame([], array_diff($solid->issues ?? [], ['multiple_shells']));
        fwrite(STDERR, sprintf("\nlowpoly pet: %d triangles of the figure, %.1f s in all\n", $stored, $seconds));

        // another base later stays faceted: the stored figure is started from, nothing is collapsed again
        $again = $this->normalize($this->dir.'/low_src.stl', $this->dir.'/oval.stl', 150, ['pedestal', 'solid'], ['pet' => true, 'pedestal' => 'oval', 'style' => 'lowpoly', 'faces' => 700]);
        $this->assertSame($stored, $again['lowpoly_faces']);
        $this->assertTrue($check->check($this->dir.'/oval.stl')->watertight);
    }

    public function test_a_faceted_bust_and_a_faceted_figure_are_cut_first_and_collapsed_after(): void
    {
        $this->python();
        MeshFixtures::pawedCylinderStl($this->dir.'/in.stl', 0.0, 60, 30.0);
        $check = app(MeshRepair::class);
        foreach (['bust' => ['cut' => 'bust', 'height' => true, 'pedestal' => 'socle'], 'figure' => ['pedestal' => 'round', 'height' => true]] as $kind => $extras) {
            $started = microtime(true);
            $r = $this->normalize($this->dir.'/in.stl', $this->dir.'/'.$kind.'.stl', 100, ['clean', 'pedestal', 'solid'], $extras + ['style' => 'lowpoly', 'faces' => 600, 'tidy' => true, 'source_out' => $this->dir.'/'.$kind.'_src.stl']);
            $this->assertArrayNotHasKey('lowpoly_error', $r, $kind);
            $stored = $this->trianglesOf($this->dir.'/'.$kind.'_src.stl');
            $this->assertEqualsWithDelta(600, $stored, 600 * 0.3, $kind);
            $this->assertSame($stored, $r['lowpoly_faces']);
            $this->assertTrue($check->check($this->dir.'/'.$kind.'.stl')->watertight, $kind);
            fwrite(STDERR, sprintf("\nlowpoly %s: %d triangles of the figure, %.1f s in all\n", $kind, $stored, microtime(true) - $started));
        }
    }

    public function test_a_figure_that_cannot_be_collapsed_stays_smooth_and_says_so(): void
    {
        $this->python();
        // a cube has twelve triangles: nothing to collapse, the count it has is the count told (no error, no change of the shape)
        MeshFixtures::cubeStl($this->dir.'/cube.stl', 1);
        $r = $this->normalize($this->dir.'/cube.stl', $this->dir.'/cube_out.stl', 60, ['clean', 'pedestal', 'solid'], ['pedestal' => 'round', 'style' => 'lowpoly', 'faces' => 300]);
        $this->assertArrayNotHasKey('lowpoly_error', $r);
        $this->assertTrue(app(MeshRepair::class)->check($this->dir.'/cube_out.stl')->watertight);
    }

    public function test_the_style_travels_with_the_request_the_faceted_model_is_gold_on_black_and_has_nothing_to_colour(): void
    {
        $this->python();
        $this->vision();
        $photo = fn () => UploadedFile::fake()->image('rex.jpg', 800, 600);
        $this->post('/api/generate', ['image' => $photo(), 'kind' => 'pet', 'consent' => 1, 'style' => 'lowpoly', 'faces' => 2000, 'pedestal_h' => 18, 'pedestal' => 'plaque', 'pedestal_name' => 'Rex'], ['Accept' => 'application/json'])->assertCreated();
        $req = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame(['lowpoly', 2000, 18.0], [$req->description['style'], $req->description['faces'], (float) $req->description['pedestal_h']]);
        $file = ModelFile::findOrFail($req->result_model_file_id);
        $this->assertTrue($file->isLowpoly());
        $r = $this->getJson('/api/generate/'.$req->token)->assertOk();
        $this->assertSame('lowpoly', $r->json('generation.options.style'));
        $this->assertSame(2000, $r->json('generation.options.faces'));
        $pet = $r->json('generation.file.generation.pet');
        $this->assertTrue($pet['lowpoly']);
        // nothing to colour by hand, no texture preview
        $this->assertNull($r->json('generation.file.paint_url'));
        $this->assertNull($r->json('generation.file.glb_url'));
        // the print is painted in the faceted palette: figure gold, base black, name gold
        $twin = ModelPainter::twinOf($file);
        $this->assertNotNull($twin);
        $palette = $twin->tool_params['paint']['palette'];
        $this->assertSame('#d4a531', $palette[0]);
        $this->assertSame('#1b1b1d', $palette[1]);
        if (isset($palette[2])) {
            $this->assertSame('#d4a531', $palette[2]);
        }

        // the smooth ones are not changed: the palette of the white figure, and a style the pet page does not know is refused
        $this->post('/api/generate', ['image' => $photo(), 'kind' => 'pet', 'consent' => 1, 'style' => 'smooth'], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame('realistic', GenerationRequest::latest('id')->firstOrFail()->description['style']);
        $this->post('/api/generate', ['image' => $photo(), 'kind' => 'pet', 'consent' => 1, 'style' => 'clay'], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post('/api/generate', ['image' => $photo(), 'kind' => 'pet', 'consent' => 1, 'style' => 'lowpoly', 'faces' => 100], ['Accept' => 'application/json'])->assertStatus(422);
        // an owner beside the animal: the realistic look only
        $this->post('/api/generate', ['image' => $photo(), 'kind' => 'pet', 'consent' => 1, 'with_person' => '1', 'style' => 'lowpoly'], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame('realistic', GenerationRequest::latest('id')->firstOrFail()->description['style']);

        // a bust and a figure: smooth is what was always made and says nothing, lowpoly is stored
        $this->post('/api/generate', ['image' => $photo(), 'kind' => 'bust', 'consent' => 1], ['Accept' => 'application/json'])->assertCreated();
        $this->assertArrayNotHasKey('style', GenerationRequest::latest('id')->firstOrFail()->description);
        $this->post('/api/generate', ['image' => $photo(), 'kind' => 'figure', 'consent' => 1, 'style' => 'lowpoly'], ['Accept' => 'application/json'])->assertCreated();
        $figure = GenerationRequest::latest('id')->firstOrFail();
        $this->assertSame(['lowpoly', PedestalChanger::FACES_DEFAULT], [$figure->description['style'], $figure->description['faces']]);
        $this->assertTrue(ModelFile::findOrFail($figure->result_model_file_id)->isLowpoly());
        $state = $this->getJson('/api/generate/'.$figure->token)->json('generation.file.generation.pedestal');
        $this->assertTrue($state['lowpoly']);
    }

    public function test_a_faceted_model_changes_its_base_and_stays_faceted(): void
    {
        $this->python();
        $this->vision();
        $uuid = $this->post('/api/generate', ['image' => UploadedFile::fake()->image('rex.jpg', 800, 600), 'kind' => 'pet', 'consent' => 1, 'style' => 'lowpoly', 'pedestal' => 'oval'], ['Accept' => 'application/json'])->assertCreated()->json('generation.file.uuid');
        $new = $this->postJson('/api/files/'.$uuid.'/pedestal', ['type' => 'plaque', 'name' => 'Bety', 'dedication' => '2020', 'pedestal_h' => 20])->assertCreated();
        $this->assertTrue($new->json('file.generation.pet.lowpoly'));
        $this->assertNull($new->json('file.paint_url'));
        $this->assertEqualsWithDelta(20.0, $new->json('file.generation.pet.pedestal_h'), 0.01);
        $twin = ModelPainter::twinOf(ModelFile::where('uuid', $new->json('file.uuid'))->firstOrFail());
        $this->assertSame('#d4a531', $twin?->tool_params['paint']['palette'][0] ?? null);
    }

    public function test_the_height_of_the_base_is_added_to_the_figure(): void
    {
        $this->python();
        MeshFixtures::pawedCylinderStl($this->dir.'/in.stl');
        $font = ['pet' => true, 'pedestal' => 'plaque', 'name' => 'Rex'];
        $auto = $this->normalize($this->dir.'/in.stl', $this->dir.'/auto.stl', 150, ['clean', 'pedestal', 'solid'], $font + ['dedication' => '2014 - 2026']);
        $tall = $this->normalize($this->dir.'/in.stl', $this->dir.'/tall.stl', 150, ['clean', 'pedestal', 'solid'], $font + ['dedication' => '2014 - 2026', 'ped_h' => 40]);
        $low = $this->normalize($this->dir.'/in.stl', $this->dir.'/low.stl', 150, ['clean', 'pedestal', 'solid'], $font + ['dedication' => '2014 - 2026', 'ped_h' => 10]);
        // the figure keeps its size; the base comes on top (the report's own heights are in the millimetres of the file)
        foreach ([[$tall, 'tall'], [$low, 'low']] as [$report, $name]) {
            $this->assertEqualsWithDelta($report['pedestal_h_mm'] - $auto['pedestal_h_mm'], $report['bbox']['z'] - $auto['bbox']['z'], 1.0, $name);
        }
        $this->assertGreaterThan($auto['bbox']['z'] + 10, $tall['bbox']['z']);
        $this->assertLessThan($auto['bbox']['z'] - 1, $low['bbox']['z']);
        $this->assertEqualsWithDelta(40.0, $tall['pedestal_h_mm'], 2.0);
        $this->assertSame($auto['pedestal_auto_mm'], $tall['pedestal_auto_mm']);
        // a low plinth with a long dedication: the lettering is smaller, still readable, and inside the face of the plinth
        $long = $this->normalize($this->dir.'/in.stl', $this->dir.'/long.stl', 150, ['clean', 'pedestal', 'solid'], ['pet' => true, 'pedestal' => 'plaque', 'name' => 'Rex', 'dedication' => 'Nejlepší kamarád na světě 2014 - 2026', 'ped_h' => 10]);
        $this->assertCount(2, $long['text_cap_mm']);
        $this->assertLessThan($auto['text_cap_mm'][0], $long['text_cap_mm'][0], 'the name is smaller on a low plinth');
        // 3 mm is what the line is set in; a 37-character line is then fitted to the face and may end a little under it
        $this->assertGreaterThanOrEqual(2.0, min($long['text_cap_mm']));
        foreach ($long['text_width_mm'] as $width) {
            $this->assertLessThanOrEqual($long['face_width_mm'], $width);
        }
        $this->assertTrue(app(MeshRepair::class)->check($this->dir.'/long.stl')->watertight);
    }

    public function test_every_base_of_a_bust_takes_a_height(): void
    {
        $this->python();
        MeshFixtures::pawedCylinderStl($this->dir.'/in.stl', 0.0, 40, 30.0);
        foreach (['round', 'square', 'hexagon', 'column', 'plaque', 'socle', 'antique', 'classic'] as $type) {
            $a = $this->normalize($this->dir.'/in.stl', $this->dir.'/'.$type.'_a.stl', 100, ['clean', 'pedestal', 'solid'], ['pedestal' => $type, 'cut' => 'bust', 'height' => true, 'name' => 'K']);
            $b = $this->normalize($this->dir.'/in.stl', $this->dir.'/'.$type.'_b.stl', 100, ['clean', 'pedestal', 'solid'], ['pedestal' => $type, 'cut' => 'bust', 'height' => true, 'name' => 'K', 'ped_h' => 1000]);
            $this->assertGreaterThan($a['pedestal_h_mm'], $b['pedestal_h_mm'], $type);
            $this->assertEqualsWithDelta($b['pedestal_h_mm'] - $a['pedestal_h_mm'], $b['bbox']['z'] - $a['bbox']['z'], 1.0, $type);
            $this->assertArrayNotHasKey('socle_fallback', $b, $type);
        }
    }

    public function test_the_sliders_range_and_the_state_the_page_gets(): void
    {
        $this->assertNull(PedestalChanger::heightRange(true, 'none', 80));
        $this->assertNull(PedestalChanger::heightRange(false, 'cut', 80));
        $plaque = PedestalChanger::heightRange(true, 'plaque', 150);
        $this->assertSame(19.5, $plaque['auto']);
        $this->assertGreaterThan($plaque['min'], $plaque['auto']);
        $this->assertLessThan($plaque['max'], $plaque['auto']);
        $socle = PedestalChanger::heightRange(false, 'socle', 100);
        $this->assertEqualsWithDelta(0.6 * $socle['auto'], $socle['min'], 0.1);
        $this->assertEqualsWithDelta(1.6 * $socle['auto'], $socle['max'], 0.1);
        $this->assertSame(12.0, PedestalChanger::heightRange(false, 'plaque', 60)['auto']);
    }

    public function test_the_pages_show_the_style_the_facets_and_the_height_in_three_languages(): void
    {
        foreach (['cs' => '', 'en' => '/en', 'es' => '/es'] as $lang => $prefix) {
            app()->setLocale($lang);
            $pet = $this->get($prefix.'/tools/pet-figurine');
            $pet->assertOk()->assertSee('value="lowpoly"', false)->assertSee('id="figure-faces"', false)->assertSee('id="figure-height"', false)->assertSee(__('pet.style.lowpoly'))->assertSee(__('look.faces'))->assertSee(__('look.height'))->assertSee(__('look.height.hint'))->assertSee(__('look.stable'));
            $figure = $this->get($prefix.'/tools/figure');
            $figure->assertOk()->assertSee('name="style"', false)->assertSee('value="lowpoly"', false)->assertSee('id="figure-faces"', false)->assertSee('id="figure-height"', false)->assertSee(__('figure.style.lowpoly'))->assertSee(__('look.height'));
        }
        $this->assertNotSame(__('look.height', [], 'cs'), __('look.height', [], 'en'));
        $this->assertNotSame(__('look.stable', [], 'en'), __('look.stable', [], 'es'));
    }

    public function test_a_tall_figure_on_small_paws_gets_a_base_that_holds_its_weight(): void
    {
        $this->python();
        $check = app(MeshRepair::class);
        // upright: a base of at least 35 % of the height, wider than the paws, covering the centre of mass with 15 % of the height
        MeshFixtures::pawedCylinderStl($this->dir.'/up.stl', 0.0, 8);
        foreach (['oval', 'round', 'plaque'] as $type) {
            $r = $this->normalize($this->dir.'/up.stl', $this->dir.'/up_'.$type.'.stl', 150, ['clean', 'pedestal', 'solid'], ['pet' => true, 'pedestal' => $type, 'name' => 'Rex']);
            $this->assertTrue($r['base_grown_for_stability'], $type);
            $this->assertGreaterThanOrEqual(52.0, min($r['footprint_mm']), $type);
            $this->assertEqualsWithDelta(150.0, $r['bbox']['z'], 0.6, 'the height of the model stays the figure\'s');
            $this->assertTrue($check->check($this->dir.'/up_'.$type.'.stl')->watertight, $type);
        }
        // leaning: the weight lies beside the paws, the base reaches it (in x, where the body leans) on its far side too
        MeshFixtures::pawedCylinderStl($this->dir.'/lean.stl', 22.0, 8);
        $up = $this->normalize($this->dir.'/up.stl', $this->dir.'/u.stl', 150, ['clean', 'pedestal', 'solid'], ['pet' => true, 'pedestal' => 'plaque']);
        $lean = $this->normalize($this->dir.'/lean.stl', $this->dir.'/l.stl', 150, ['clean', 'pedestal', 'solid'], ['pet' => true, 'pedestal' => 'plaque']);
        $this->assertTrue($lean['base_grown_for_stability']);
        $this->assertGreaterThan($up['footprint_mm'][0] + 3.0, $lean['footprint_mm'][0], 'stretched towards the weight');
        $this->assertEqualsWithDelta($up['footprint_mm'][1], $lean['footprint_mm'][1], 3.0);
        $this->assertGreaterThanOrEqual(52.0, min($lean['footprint_mm']));
        // a low and wide footprint keeps the small base it has today
        MeshFixtures::tableStl($this->dir.'/dog.stl', 4.0);
        $dog = $this->normalize($this->dir.'/dog.stl', $this->dir.'/dog.stl.out', 80, ['clean', 'pedestal', 'solid'], ['pet' => true, 'pedestal' => 'oval']);
        $this->assertFalse($dog['base_grown_for_stability']);
    }

    public function test_the_bases_of_a_bust_or_a_figure_follow_the_same_rule(): void
    {
        $this->python();
        // a tall slim figure (a cylinder of 14 mm radius, 150 mm high) on a round base: the base is no narrower than 35 % of the height
        MeshFixtures::pawedCylinderStl($this->dir.'/up.stl', 0.0, 8);
        foreach (['round', 'square', 'column', 'plaque'] as $type) {
            $r = $this->normalize($this->dir.'/up.stl', $this->dir.'/f_'.$type.'.stl', 150, ['clean', 'pedestal', 'solid'], ['pedestal' => $type, 'height' => true]);
            $this->assertTrue($r['base_grown_for_stability'], $type);
            $this->assertGreaterThanOrEqual(52.0, min($r['footprint_mm']), $type);
        }
    }
}
