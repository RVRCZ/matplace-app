<?php

namespace Tests\Feature;

use App\Domain\Tools\ModelPainter;
use App\Engines\Mesh\StlFile;
use App\Engines\Mesh\SupportBlocker;
use App\Engines\Mesh\ThreeMfWriter;
use App\Engines\Repair\PythonTool;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MeshFixtures;
use Tests\TestCase;

/**
 * The supports of a figure on its own base (docs/AX.md §24; F26-000246, 6 Dec 2026): a trophy and the coloured twin of one are sliced
 * like a figure from a photo – supports may stand on the model, at the figures' angle – and the project carries an Orca support blocker
 * over the base, so nothing grows on its walls, under its letters or from the bed beside it. A plain upload keeps the farm's own settings.
 */
final class TrophySupportsOnBaseTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engines.generator' => 'fake', 'engines.repair' => 'trimesh', 'farm.slice_on_demand' => false, 'farm.public' => true, 'farm.settings.admin_email' => 'farm@example.com']);
        Storage::fake('models');
        Storage::fake('farm');
        Storage::fake('local');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->dir = sys_get_temp_dir().'/mp_tsob_'.uniqid();
        @mkdir($this->dir, 0777, true);
    }

    private function python(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    /** The S1 changes spools by itself and holds the farm's silk black and gold. */
    private function changer(): void
    {
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        [$runner] = FarmAgent::issue('test agent');
        $s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $runner->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        $silk = fn (string $name) => FarmColor::whereHas('material', fn ($m) => $m->where('code', 'PLA')->where('finish', 'silk'))->where('name', $name)->orderBy('id')->get()->first(fn (FarmColor $c) => ! $c->isPatterned());
        $slots = $s1->slots()->orderBy('slot')->get();
        $slots[0]->update(['farm_color_id' => $silk('černá')->id, 'remaining_g' => 900, 'enabled' => true]);
        $slots[1]->update(['farm_color_id' => $silk('zlatá')->id, 'remaining_g' => 900, 'enabled' => true]);
    }

    /** @return array{0: string, 1: string} the 3D model and the model settings of a project */
    private function project(string $path): array
    {
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true, $path);
        $out = [(string) $zip->getFromName('3D/3dmodel.model'), (string) $zip->getFromName('Metadata/model_settings.config')];
        $zip->close();

        return $out;
    }

    private function trophy(array $more = []): ModelFile
    {
        $r = $this->actingAs($this->user)->postJson('/api/trophy/make', $more + ['figure' => 'cup', 'name' => 'Jan Novák', 'dedication' => 'Okresní přebor 2026', 'style' => 'smooth', 'target_mm' => 80]);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady());

        return $file;
    }

    public function test_a_trophy_and_its_coloured_twin_are_figures_on_their_own_base_and_an_upload_is_not(): void
    {
        $this->python();
        $file = $this->trophy();
        $twin = ModelPainter::twinOf($file)->refresh();
        $this->assertSame('paint', $twin->origin);
        $this->assertTrue($file->standsOnOwnBase());
        $this->assertTrue($twin->standsOnOwnBase(), 'the twin is followed to its trophy');
        $this->assertEqualsWithDelta(30.0, $twin->baseHeightMm(), 0.5);
        $upload = ModelFile::factory()->create(['origin' => 'upload']);
        $this->assertFalse($upload->standsOnOwnBase());
        $this->assertNull($upload->baseHeightMm());
        $this->assertTrue(ModelFile::factory()->create(['origin' => 'generated', 'origin_ref' => 'tok'])->standsOnOwnBase());
    }

    public function test_the_painted_trophy_is_sliced_with_supports_on_its_base_at_the_figure_angle_and_a_blocker_over_the_base(): void
    {
        $this->python();
        $this->changer();
        $file = $this->trophy();
        $o = $this->actingAs($this->user)->postJson('/api/trophy/order', ['file' => $file->uuid, 'color' => 'gold'])->assertCreated();
        $order = FarmOrder::where('token', basename($o->json('url')))->firstOrFail();
        $this->assertSame('paint', $order->modelFile->origin);
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, (string) $order->error.' '.json_encode($order->timings));
        $process = $order->slice_params['overrides']['process'];
        $this->assertSame('0', $process['support_on_build_plate_only']);
        $this->assertGreaterThanOrEqual(32, (int) $process['support_threshold_angle']);
        $this->assertTrue($order->onePlate());
        $this->assertTrue($order->timings['support_blocker'] ?? false, json_encode($order->timings));
        [$model, $settings] = $this->project(Storage::disk('farm')->path($order->dir().'/plate.3mf'));
        $this->assertStringContainsString('subtype="support_blocker"', $settings);
        $this->assertStringContainsString('subtype="normal_part"', $settings);
        $this->assertStringContainsString('<components>', $model);
        $this->assertStringContainsString('paint_color=', $model, 'the painting stays on the figure');
        // the box: under the base's top, from under the bed
        preg_match('/<object id="(\d+)" name="support_blocker" type="model"><mesh><vertices>(.*?)<\/vertices>/s', $model, $b);
        preg_match_all('/z="([^"]+)"/', $b[2], $zs);
        $this->assertLessThan(0, min(array_map('floatval', $zs[1])));
        $this->assertEqualsWithDelta(30.0 - SupportBlocker::TOP_GAP_MM, max(array_map('floatval', $zs[1])) - min(array_map('floatval', $zs[1])) - 1.0, 0.6);
    }

    public function test_a_trophy_in_one_colour_gets_its_blocker_in_a_project_of_one_copy_and_an_upload_keeps_the_farm_defaults(): void
    {
        $this->python();
        $file = $this->trophy(['style' => 'lowpoly']);
        $o = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid])->assertCreated();
        $order = FarmOrder::where('token', basename($o->json('url')))->firstOrFail();
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, (string) $order->error);
        $this->assertFalse($order->isByParts());
        $process = $order->slice_params['overrides']['process'];
        $this->assertSame('0', $process['support_on_build_plate_only']);
        $this->assertGreaterThanOrEqual(32, (int) $process['support_threshold_angle']);
        $this->assertTrue($order->timings['support_blocker'] ?? false, json_encode($order->timings));
        [$model, $settings] = $this->project(Storage::disk('farm')->path($order->dir().'/plate.3mf'));
        $this->assertSame(1, substr_count($settings, 'subtype="support_blocker"'));

        // a plain upload: the printer's own settings (supports from the bed only as the farm has them, its 25°), no blocker
        $path = $this->dir.'/cube.stl';
        MeshFixtures::cubeStl($path, 20.0);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'cube.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $plain = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated()->json('url')))->firstOrFail();
        $this->assertSame(FarmOrder::STATUS_SLICED, $plain->status, (string) $plain->error);
        $p = $plain->slice_params['overrides']['process'];
        $this->assertArrayNotHasKey('support_on_build_plate_only', $p);
        $this->assertSame('25', $p['support_threshold_angle']);
        $this->assertArrayNotHasKey('support_blocker', (array) $plain->timings);
        $this->assertFileDoesNotExist(Storage::disk('farm')->path($plain->dir().'/plate.3mf'));
    }

    /**
     * Combined supports (Roman 9 Dec 2026, F26-000253, docs/AX.md §25): the box covers the base and a small margin only, not the figure
     * that reaches beyond it, so the figure's trees go to the bed beside the base where they can and stand on its top only where they cannot.
     */
    public function test_the_blocker_covers_the_base_and_its_margin_not_the_figure_beyond_it(): void
    {
        $base = $this->dir.'/base.stl';
        $figure = $this->dir.'/figure.stl';
        $whole = $this->dir.'/whole.stl';
        MeshFixtures::cubeStl($base, 30.0);                 // the base: x, y 0..30, z 0..30
        MeshFixtures::cubeStl($this->dir.'/f.stl', 60.0);
        StlFile::translate($this->dir.'/f.stl', $figure, [-15.0, -15.0, 30.0]);   // the figure on it, 15 mm beyond the base all round
        StlFile::concat([$base, $figure], $whole);
        $path = $this->dir.'/figure.3mf';
        ThreeMfWriter::write($path, [['name' => 'print', 'stl' => $whole, 'extruder' => 1]]);
        $box = SupportBlocker::add($path, 30.0)[1];
        $this->assertEqualsWithDelta([-3.0, -3.0, 33.0, 33.0], [$box[0], $box[1], $box[3], $box[4]], 0.01, 'the base and 3 mm, not the figure (−15…45)');
        $this->assertEqualsWithDelta(30.0 - SupportBlocker::TOP_GAP_MM, $box[5], 0.01);
        // the margin is the farm's to choose
        ThreeMfWriter::write($path, [['name' => 'print', 'stl' => $whole, 'extruder' => 1]]);
        $this->assertEqualsWithDelta(-5.0, SupportBlocker::add($path, 30.0, 5.0)[1][0], 0.01);
    }

    public function test_the_blocker_wraps_every_placed_copy_and_leaves_a_project_of_parts_alone(): void
    {
        $stl = $this->dir.'/tower.stl';
        MeshFixtures::cubeStl($stl, 40.0);
        $path = $this->dir.'/copies.3mf';
        ThreeMfWriter::write($path, [['name' => 'print', 'stl' => $stl, 'extruder' => 2]], [], [[10, 10], [60, 10, 0, 1]]);
        $boxes = SupportBlocker::add($path, 30.0);
        $this->assertCount(1, $boxes);
        [$model, $settings] = $this->project($path);
        $this->assertSame(2, substr_count($settings, 'subtype="support_blocker"'), 'a whole object per copy');
        $this->assertSame(2, substr_count($model, '<components>'));
        $this->assertStringContainsString('<metadata key="extruder" value="2"/>', $settings);
        $box = $boxes[1];
        $this->assertEqualsWithDelta(40.0 + 2 * SupportBlocker::MARGIN_MM, $box[3] - $box[0], 0.01, 'as wide as the base and its margin');
        $this->assertEqualsWithDelta(30.0 - SupportBlocker::TOP_GAP_MM, $box[5] - ($box[2] + 1.0), 0.001);
        // twice is once: a project of components already is not wrapped again
        $this->assertSame([], SupportBlocker::add($path, 30.0));
        // nothing to block on a base too low
        ThreeMfWriter::write($path, [['name' => 'print', 'stl' => $stl, 'extruder' => 1]]);
        $this->assertSame([], SupportBlocker::add($path, 0.5));
    }
}
