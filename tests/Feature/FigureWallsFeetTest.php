<?php

namespace Tests\Feature;

use App\Engines\Repair\PythonTool;
use App\Jobs\PrepareFarmOrder;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmMaterial;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterMaterial;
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
 * F26-000251 (9 Dec 2026, docs/AL.md §10.15): the all-silk volleyball trophy lost both legs at the ankle (2 walls round sparse
 * infill) when its supports came off, and the tree feet left dotted ovals on the base's top. A figure on its own base now prints
 * farm.figure_wall_loops walls, every cross-section under farm.figure_solid_area_mm2 solid, and its trees stand off the base by whole layers of at least 0.2 mm on a sparse first interface.
 */
final class FigureWallsFeetTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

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
    }

    private function python(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    private function silk(string $name): FarmColor
    {
        return FarmColor::whereHas('material', fn ($m) => $m->where('code', 'PLA')->where('finish', 'silk'))->where('name', $name)->orderBy('id')->get()->first(fn (FarmColor $c) => ! $c->isPatterned());
    }

    private function machine(): FarmPrinter
    {
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        [$runner] = FarmAgent::issue('test agent');
        $s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $runner->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        $slots = $s1->slots()->orderBy('slot')->get();
        $slots[0]->update(['farm_color_id' => $this->silk('černá')->id, 'remaining_g' => 900, 'enabled' => true]);
        $slots[1]->update(['farm_color_id' => $this->silk('zlatá')->id, 'remaining_g' => 900, 'enabled' => true]);

        return $s1;
    }

    /** The painted trophy of black and gold silk, sliced again at `$quality` with the order's own settings. */
    private function trophy(string $quality, array $order = []): FarmOrder
    {
        $r = $this->actingAs($this->user)->postJson('/api/trophy/make', ['figure' => 'cup', 'name' => 'Jan Novák', 'dedication' => 'Okresní přebor 2026', 'style' => 'smooth', 'target_mm' => 80, 'figure_color' => 'gold']);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $o = $this->actingAs($this->user)->postJson('/api/trophy/order', ['file' => $file->uuid, 'color' => 'gold'])->assertCreated();
        $farm = FarmOrder::where('token', basename($o->json('url')))->firstOrFail();

        return $this->again($farm, ['quality' => $quality] + $order);
    }

    private function again(FarmOrder $order, array $fill): FarmOrder
    {
        $order->forceFill($fill + ['status' => FarmOrder::STATUS_UPLOADED, 'stage' => 'checking'])->save();
        app()->call([new PrepareFarmOrder($order->id), 'handle']);
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, (string) $order->error.' '.json_encode($order->timings));

        return $order;
    }

    public function test_the_feet_stand_off_by_whole_layers_of_at_least_two_tenths_on_a_sparse_first_interface(): void
    {
        $feet = fn (float $layer, float $nozzle = 0.4) => PrepareFarmOrder::figureFeetRelease($layer, $nozzle);
        $this->assertSame(['support_bottom_z_distance' => '0.2', 'support_bottom_interface_spacing' => '1'], $feet(0.2));
        $this->assertSame('0.24', $feet(0.12)['support_bottom_z_distance']);
        $this->assertSame('0.28', $feet(0.28)['support_bottom_z_distance']);
        $this->assertSame('0.12', $feet(0.06, 0.2)['support_bottom_z_distance']);
        // the top keeps the same rule
        $this->assertSame('0.24', PrepareFarmOrder::silkSupportRelease(0.12)['support_top_z_distance']);
        config(['farm.figure_support_bottom_spacing' => 0.8]);
        $this->assertSame('0.8', $feet(0.2)['support_bottom_interface_spacing']);
    }

    public function test_the_trees_let_go_of_the_figure_two_standard_layers_above_and_farther_from_its_sides(): void
    {
        // F26-000280 (20 Dec 2026): a horse's legs of 2–4 mm snapped with the supports
        $free = fn (float $layer, float $nozzle = 0.4) => PrepareFarmOrder::figureSupportRelease($layer, $nozzle);
        $this->assertSame(['support_top_z_distance' => '0.4', 'support_object_xy_distance' => '0.8'], $free(0.2));
        $this->assertSame('0.24', $free(0.12)['support_top_z_distance'], 'fine layers keep their two layers');
        $this->assertSame('0.28', $free(0.28)['support_top_z_distance']);
        config(['farm.figure_support_gap_mm' => 0, 'farm.figure_support_xy_mm' => 0]);
        $this->assertSame([], $free(0.2), 'both switched off: as before');
    }

    public function test_a_trophy_gets_four_walls_and_feet_that_stand_off_its_base(): void
    {
        $this->python();
        $this->machine();
        $order = $this->trophy('standard');
        $process = $order->slice_params['overrides']['process'];
        $this->assertSame('4', $process['wall_loops']);
        $this->assertSame('100', $process['minimum_sparse_infill_area'], 'thin cross-sections solid');
        $this->assertSame('0.2', $process['support_bottom_z_distance']);
        $this->assertSame('1', $process['support_bottom_interface_spacing']);
        $this->assertSame('0.4', $process['support_top_z_distance'], 'two layers above the trees at 0.2 mm');
        $this->assertSame('0.8', $process['support_object_xy_distance']);
        $this->assertSame('0', $process['support_on_build_plate_only']);
        $this->assertArrayNotHasKey('support_interface_bottom_layers', $process, 'the bottom interface stays: Orca keeps the gap only under one');
        $this->assertArrayNotHasKey('tree_support_auto_brim', $process, 'the tree brim never reached the base (measured)');
        if ($out = env('FIGURE_PROCESS_OUT')) {
            file_put_contents($out, json_encode($process, JSON_PRETTY_PRINT));
        }

        $fine = $this->again($order, ['quality' => 'fine'])->slice_params['overrides']['process'];
        $this->assertSame('0.24', $fine['support_bottom_z_distance'], 'two layers at 0.12 mm');
        $this->assertSame('0.24', $fine['support_top_z_distance']);
    }

    public function test_a_row_the_customer_or_the_admin_naming_the_walls_wins(): void
    {
        $this->python();
        $printer = $this->machine();
        FarmPrinterMaterial::create(['farm_printer_id' => $printer->id, 'farm_material_id' => FarmMaterial::where('code', 'PLA')->where('finish', 'silk')->firstOrFail()->id,
            'overrides' => ['process' => ['wall_loops' => '3', 'support_bottom_z_distance' => '0.3']], 'status' => 'active', 'source' => 'manual']);
        $order = $this->trophy('standard');
        $process = $order->slice_params['overrides']['process'];
        $this->assertSame('3', $process['wall_loops'], 'the tuning row');
        $this->assertSame('100', $process['minimum_sparse_infill_area'], 'a key the row does not name still comes');
        $this->assertSame('0.3', $process['support_bottom_z_distance']);
        $this->assertSame('5', $this->again($order, ['print_settings' => ['walls' => 5]])->slice_params['overrides']['process']['wall_loops'], 'the customer');
        $this->assertSame('6', $this->again($order, ['print_settings' => null, 'admin_overrides' => ['wall_loops' => '6']])->slice_params['overrides']['process']['wall_loops'], 'the admin');
    }

    public function test_supports_off_keeps_the_walls_and_drops_the_feet_and_zero_walls_switch_it_off(): void
    {
        $this->python();
        $this->machine();
        $order = $this->trophy('standard', ['supports' => 'off']);
        $process = $order->slice_params['overrides']['process'];
        $this->assertSame('4', $process['wall_loops']);
        $this->assertArrayNotHasKey('support_bottom_z_distance', $process);
        $this->assertSame('100', $process['minimum_sparse_infill_area']);
        config(['farm.figure_wall_loops' => 0, 'farm.figure_solid_area_mm2' => 0]);
        $off = $this->again($order, [])->slice_params['overrides']['process'];
        $this->assertArrayNotHasKey('wall_loops', $off);
        $this->assertArrayNotHasKey('minimum_sparse_infill_area', $off);
    }

    public function test_a_plain_upload_is_sliced_as_before(): void
    {
        $path = sys_get_temp_dir().'/mp_fwf_'.uniqid().'.stl';
        MeshFixtures::cubeStl($path, 20.0);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'cube.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $order = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated()->json('url')))->firstOrFail();
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, (string) $order->error);
        $process = $order->slice_params['overrides']['process'];
        foreach (['wall_loops', 'minimum_sparse_infill_area', 'support_bottom_z_distance', 'support_bottom_interface_spacing'] as $k) {
            $this->assertArrayNotHasKey($k, $process, $k);
        }
    }
}
