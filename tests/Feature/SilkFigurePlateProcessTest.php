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
 * F26-000250 (8 Dec 2026, docs/AL.md §10.14): a volleyball trophy, black PLA+ base and gold silk figure on one plate of a Kobra X, was
 * sliced with the base's process rows alone – none of the silk's tuning – and its supports one layer under the silk. A plate of several
 * filaments now takes every filament's process rows, the one reaching highest winning a key two of them name; a print with silk in it
 * gets its supports two layers (at least 0.2 mm) under the model on one top interface layer. A print of one filament is sliced as before.
 */
final class SilkFigurePlateProcessTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $dir;

    /** The silk rows of the Kobra X as tuned on 7 Dec 2026 (ids 116/157/158 on production). */
    private const SILK_PROCESS = ['outer_wall_speed' => '80', 'sparse_infill_density' => '25%', 'tree_support_tip_diameter' => '1.5', 'tree_support_branch_diameter' => '3',
        'tree_support_branch_diameter_organic' => '3', 'tree_support_top_rate' => '50%'];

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
        $this->dir = sys_get_temp_dir().'/mp_sfpp_'.uniqid();
        @mkdir($this->dir, 0777, true);
    }

    private function kind(string $code, string $finish): FarmMaterial
    {
        return FarmMaterial::where('code', $code)->where('finish', $finish)->firstOrFail();
    }

    private function colour(string $code, string $finish, string $name): FarmColor
    {
        return FarmColor::where('farm_material_id', $this->kind($code, $finish)->id)->where('name', $name)->orderBy('id')->get()->first(fn (FarmColor $c) => ! $c->isPatterned())
            ?? $this->fail("no $code $finish $name in the seeder");
    }

    /** The S1 as an agent's machine with a changer, the given colours in its first slots, the rest empty. */
    private function machine(FarmColor ...$colours): FarmPrinter
    {
        $s1 = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        [$runner] = FarmAgent::issue('test agent');
        $s1->update(['mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $runner->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        foreach ($s1->slots()->orderBy('slot')->get() as $i => $slot) {
            $c = $colours[$i] ?? null;
            $slot->update(['farm_color_id' => $c?->id, 'remaining_g' => $c ? 900 : 0, 'enabled' => $c !== null]);
        }

        return $s1;
    }

    private function row(FarmPrinter $printer, FarmMaterial $kind, array $process): void
    {
        FarmPrinterMaterial::create(['farm_printer_id' => $printer->id, 'farm_material_id' => $kind->id, 'overrides' => ['process' => $process], 'status' => 'active', 'source' => 'manual']);
    }

    private function python(): void
    {
        if (! app(PythonTool::class)->available()) {
            $this->markTestSkipped('Python is not installed.');
        }
    }

    public function test_the_filament_that_reaches_highest_wins_a_key_and_every_filament_adds_its_own(): void
    {
        $base = ['process' => ['outer_wall_speed' => '150', 'wall_loops' => '3'], 'top' => 30.0, 'volume' => 50000.0];
        $figure = ['process' => self::SILK_PROCESS, 'top' => 150.0, 'volume' => 20000.0];
        $r = PrepareFarmOrder::plateProcess([0 => $base, 1 => $figure]);
        $this->assertSame([1, 0], $r['order']);
        $this->assertSame('80', $r['process']['outer_wall_speed'], 'the figure over its base');
        $this->assertSame('3', $r['process']['wall_loops'], 'the base adds what the figure does not name');
        $this->assertSame('1.5', $r['process']['tree_support_tip_diameter']);
        // the other way round on the plate: the figure is still the one that reaches highest
        $this->assertSame('80', PrepareFarmOrder::plateProcess([0 => $figure, 1 => $base])['process']['outer_wall_speed']);
        // as high as each other: the one with more volume, then the lower filament
        $tie = PrepareFarmOrder::plateProcess([0 => ['top' => 40.0] + $figure, 1 => ['top' => 40.0, 'volume' => 90000.0] + $base]);
        $this->assertSame([1, 0], $tie['order']);
        $this->assertSame('150', $tie['process']['outer_wall_speed']);
        $same = PrepareFarmOrder::plateProcess([0 => ['process' => ['a' => '1'], 'top' => 10.0, 'volume' => 5.0], 1 => ['process' => ['a' => '2'], 'top' => 10.0, 'volume' => 5.0]]);
        $this->assertSame('1', $same['process']['a']);
        // no rows at all: nothing
        $this->assertSame([], PrepareFarmOrder::plateProcess([0 => ['process' => [], 'top' => 1.0, 'volume' => 1.0], 1 => ['process' => [], 'top' => 2.0, 'volume' => 1.0]])['process']);
    }

    public function test_silk_supports_stand_off_by_whole_layers_of_at_least_two_tenths(): void
    {
        $gap = fn (float $layer, float $nozzle = 0.4) => PrepareFarmOrder::silkSupportRelease($layer, $nozzle)['support_top_z_distance'];
        $this->assertSame('0.24', $gap(0.12), 'fine: two layers');
        $this->assertSame('0.2', $gap(0.2), 'standard: one layer, not 0.4');
        $this->assertSame('0.28', $gap(0.28));
        $this->assertSame('0.2', $gap(0.1));
        $this->assertSame('0.3', $gap(0.15));
        $this->assertSame('0.12', $gap(0.06, 0.2), 'a 0.2 nozzle: half of it, in whole layers');
        $this->assertSame('1', PrepareFarmOrder::silkSupportRelease(0.12)['support_interface_top_layers']);
        config(['farm.silk_support_gap_mm' => 0.3, 'farm.silk_support_interface_layers' => 2]);
        $this->assertSame(['support_top_z_distance' => '0.36', 'support_interface_top_layers' => '2'], PrepareFarmOrder::silkSupportRelease(0.12));
    }

    public function test_the_painted_trophy_on_a_black_pla_plus_base_takes_the_silk_figures_tuning_and_its_supports_let_go(): void
    {
        $this->python();
        $black = $this->colour('PLA+', 'solid', 'černá');
        $gold = $this->colour('PLA', 'silk', 'zlatá');
        $printer = $this->machine($black, $gold);
        // the base's kind names the outer wall and the walls; the silk its tuning (the rows of 7 Dec 2026)
        $this->row($printer, $this->kind('PLA+', 'solid'), ['outer_wall_speed' => '150', 'wall_loops' => '3']);
        $this->row($printer, $this->kind('PLA', 'silk'), self::SILK_PROCESS);
        $r = $this->actingAs($this->user)->postJson('/api/trophy/make', ['figure' => 'cup', 'name' => 'Jan Novák', 'dedication' => 'Okresní přebor 2026', 'style' => 'smooth', 'target_mm' => 80, 'figure_color' => 'gold']);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $o = $this->actingAs($this->user)->postJson('/api/trophy/order', ['file' => $file->uuid, 'color' => 'gold', 'quality' => 'fine'])->assertCreated();
        $order = FarmOrder::where('token', basename($o->json('url')))->firstOrFail();
        $order->update(['quality' => 'fine']);
        $order->forceFill(['status' => FarmOrder::STATUS_UPLOADED, 'stage' => 'checking'])->save();
        app()->call([new PrepareFarmOrder($order->id), 'handle']);
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, (string) $order->error.' '.json_encode($order->timings));
        $this->assertTrue($order->onePlate());
        $spools = collect($order->partPlates())->pluck('color_id')->unique()->values()->all();
        $this->assertEqualsCanonicalizing([$black->id, $gold->id], $spools, 'base black PLA+, figure gold silk');
        $process = $order->slice_params['overrides']['process'];
        foreach (self::SILK_PROCESS as $k => $v) {
            $this->assertSame($v, $process[$k], $k.': the silk figure\'s tuning reaches the plate');
        }
        $this->assertSame('3', $process['wall_loops'], 'the base\'s own keys stay');
        $this->assertSame('0.12', $process['layer_height']);
        $this->assertSame('0.24', $process['support_top_z_distance'], 'two layers under the silk');
        $this->assertSame('1', $process['support_interface_top_layers']);
        $gold1 = collect($order->partPlates())->firstWhere('color_id', $gold->id)['extruder'] - 1;
        $this->assertStringStartsWith('T'.$gold1.'>', (string) ($order->timings['plate_process'] ?? ''), json_encode($order->timings));
        // the supports still stand on the base, at the figures' angle, the blocker over the base (docs/AX.md §24)
        $this->assertSame('0', $process['support_on_build_plate_only']);
        $this->assertTrue($order->timings['support_blocker'] ?? false);
        if ($out = env('SILK_PLATE_PROCESS_OUT')) {
            file_put_contents($out, json_encode($process, JSON_PRETTY_PRINT));
        }
    }

    /** A design of two parts in the same layers (FarmOnePlateTest): a 20 mm body and a 6 mm bar set into it, the bar in another colour. */
    private function design(): ModelFile
    {
        $path = $this->dir.'/inlay.stl';
        MeshFixtures::cubeStl($path, 20.0);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'inlay.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $file = ModelFile::where('uuid', $uuid)->firstOrFail();
        $dir = dirname(Storage::disk(ModelFile::DISK)->path($file->storage_path)).'/parts';
        mkdir($dir, 0777, true);
        MeshFixtures::cubeStl($dir.'/color_1.stl', 20.0);
        MeshFixtures::cubeStl($dir.'/color_2.stl', 6.0);
        $file->forceFill(['origin' => 'tool', 'origin_ref' => 'gcode', 'tool_params' => ['parts' => ['color_1', 'color_2'], 'multi_material' => true,
            'part_colors' => ['color_1' => ['hex' => '#f4f4f0'], 'color_2' => ['hex' => '#1b1b1d']]]])->save();

        return $file;
    }

    private function plate(ModelFile $file, FarmColor $body, FarmColor $bar): FarmOrder
    {
        $r = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid, 'color' => $body->id, 'by_parts' => 1, 'part_color' => ['color_2' => $bar->id], 'quality' => 'fine'])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, (string) $order->error.' '.json_encode($order->timings));
        $this->assertTrue($order->onePlate());

        return $order;
    }

    public function test_a_plate_of_two_pla_plus_colours_is_sliced_as_before(): void
    {
        $this->python();
        $white = $this->colour('PLA+', 'solid', 'bílá');
        $black = $this->colour('PLA+', 'solid', 'černá');
        $printer = $this->machine($white, $black);
        $this->row($printer, $this->kind('PLA+', 'solid'), ['outer_wall_speed' => '150', 'wall_loops' => '3']);
        $order = $this->plate($this->design(), $white, $black);
        $process = $order->slice_params['overrides']['process'];
        // the kind's row, as the order's own kind gave it before; nothing of silk
        $this->assertSame('150', $process['outer_wall_speed']);
        $this->assertSame('3', $process['wall_loops']);
        foreach (['support_top_z_distance', 'support_interface_top_layers', 'tree_support_tip_diameter', 'sparse_infill_density'] as $k) {
            $this->assertArrayNotHasKey($k, $process, $k);
        }
        $this->assertSame('T0>T1', $order->timings['plate_process'] ?? null);
    }

    public function test_a_silk_inlay_lower_than_its_body_adds_its_tuning_and_the_body_keeps_its_keys(): void
    {
        $this->python();
        $white = $this->colour('PLA+', 'solid', 'bílá');
        $silk = $this->colour('PLA', 'silk', 'černá');
        $printer = $this->machine($white, $silk);
        $this->row($printer, $this->kind('PLA+', 'solid'), ['outer_wall_speed' => '150', 'wall_loops' => '3']);
        $this->row($printer, $this->kind('PLA', 'silk'), self::SILK_PROCESS);
        $process = $this->plate($this->design(), $white, $silk)->slice_params['overrides']['process'];
        $this->assertSame('150', $process['outer_wall_speed'], 'the body reaches highest: its outer wall');
        $this->assertSame('3', $process['wall_loops']);
        $this->assertSame('1.5', $process['tree_support_tip_diameter'], 'the inlay adds what the body does not name');
        $this->assertSame('25%', $process['sparse_infill_density']);
        $this->assertSame('0.24', $process['support_top_z_distance'], 'silk on the plate: its supports let go');
    }

    public function test_one_filament_keeps_its_own_rows_and_silk_alone_gets_the_release(): void
    {
        $path = $this->dir.'/cube.stl';
        MeshFixtures::cubeStl($path, 20.0);
        $plus = $this->colour('PLA+', 'solid', 'bílá');
        $gold = $this->colour('PLA', 'silk', 'zlatá');
        $printer = $this->machine($plus, $gold);
        $this->row($printer, $this->kind('PLA+', 'solid'), ['outer_wall_speed' => '150', 'wall_loops' => '3']);
        $this->row($printer, $this->kind('PLA', 'silk'), self::SILK_PROCESS);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'cube.stl', null, null, true)])->assertCreated()->json('file.uuid');
        $order = fn (FarmColor $c, string $q) => FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $c->id, 'quality' => $q])->assertCreated()->json('url')))->firstOrFail();

        // PLA+: its own row as always, nothing of the silk, no release
        $p = $order($plus, 'fine');
        $this->assertSame(FarmOrder::STATUS_SLICED, $p->status, (string) $p->error);
        $this->assertSame($plus->id, (int) $p->farm_color_id);
        $process = $p->slice_params['overrides']['process'];
        $this->assertSame('150', $process['outer_wall_speed']);
        $this->assertSame('3', $process['wall_loops']);
        $this->assertArrayNotHasKey('tree_support_tip_diameter', $process);
        $this->assertArrayNotHasKey('support_top_z_distance', $process);
        $this->assertArrayNotHasKey('support_interface_top_layers', $process);
        $this->assertArrayNotHasKey('plate_process', (array) $p->timings);

        // silk in one colour: its row and the release computed for its layer (0.2 mm standard: one layer of 0.2)
        $s = $order($gold, 'standard');
        $this->assertSame(FarmOrder::STATUS_SLICED, $s->status, (string) $s->error);
        $process = $s->slice_params['overrides']['process'];
        $this->assertSame('80', $process['outer_wall_speed']);
        $this->assertSame('1.5', $process['tree_support_tip_diameter']);
        $this->assertSame('0.2', $process['support_top_z_distance']);
        $this->assertSame('1', $process['support_interface_top_layers']);

        // supports off: nothing to release
        $off = FarmOrder::where('token', basename($this->actingAs($this->user)->postJson('/farm/orders', ['file' => $uuid, 'color' => $gold->id, 'quality' => 'fine', 'supports' => 'off'])->assertCreated()->json('url')))->firstOrFail();
        $this->assertArrayNotHasKey('support_top_z_distance', $off->slice_params['overrides']['process']);
    }
}
