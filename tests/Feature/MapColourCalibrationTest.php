<?php

namespace Tests\Feature;

use App\Domain\Farm\PreSliceQuote;
use App\Domain\Files\PaintedColors;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapColours;
use App\Engines\Contracts\Slicer;
use App\Jobs\ProcessModelFile;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The calibration of a map's price in colours on the tool changer (docs/W.md section 20) with the real OrcaSlicer 2.5 and
 * the Core One INDX profiles: a map built by `matplace:map-place … --tools=8 --land=0.4 --out=<dir>` (its colour project
 * `model.stl.design.3mf` and `report.json`) is ordered in colour on an INDX holding eight colours, sliced as the farm slices
 * it, and the slice's minutes and grams are written next to what the price before the slice says (MAP_CALIBRATION_OUT).
 * Skipped unless ORCA25_LOCAL (orca-slicer.exe 2.5) and MAP_COLOUR_DIR are set: it runs on Roman's PC only.
 */
final class MapColourCalibrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_colour_map_sliced_with_the_real_orca_against_its_price_before_the_slice(): void
    {
        $exe = (string) env('ORCA25_LOCAL', '');
        $dir = rtrim((string) env('MAP_COLOUR_DIR', ''), '/\\');
        if ($exe === '' || ! is_file($exe) || $dir === '' || ! is_file($dir.'/model.stl.design.3mf') || ! is_file($dir.'/report.json')) {
            $this->markTestSkipped('ORCA25_LOCAL and MAP_COLOUR_DIR not set: the real slice runs on Roman\'s PC only');
        }
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        config(['engines.slicer' => 'orca', 'engines.orca.bin' => $exe, 'engines.orca.bin_toolchanger' => $exe, 'engines.orca.xvfb' => false, 'engines.orca.cache' => false,
            'engines.orca.work_dir' => sys_get_temp_dir().'/mp_orca_'.uniqid(), 'engines.orca.timeout' => 1800,
            'engines.mesh.decimate_above' => 50_000_000, 'engines.mesh.big_slice_s' => 100_000]);
        $this->app->forgetInstance(Slicer::class);

        // the Core One INDX run by the agent, the only machine: the eight colours of the map's palette in its tools
        FarmPrinter::query()->update(['enabled' => false]);
        [$agent] = FarmAgent::issue('test agent');
        $pla = FarmColor::firstOrFail()->farm_material_id;
        $indx = FarmPrinter::create([
            'name' => 'Core One INDX', 'code' => 'C1', 'model' => 'Prusa CORE One+ INDX', 'key' => 'core-one-01', 'mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $agent->id,
            'enabled' => true, 'bed_x' => 250, 'bed_y' => 220, 'bed_z' => 270, 'nozzle_mm' => 0.4, 'machine_profile' => 'machine_coreone_indx8t.json',
            'process_profiles' => ['standard' => 'process_standard_coreone_indx8t.json'], 'time_factor' => 1, 'weight_factor' => 1,
            'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE, 'bed_clear' => true,
        ]);
        $hexes = array_values(array_unique(array_map('strtolower', MapBuilder::DESIGN)));
        foreach (range(0, 7) as $i) {
            $c = FarmColor::create(['farm_material_id' => $pla, 'name' => 'Barva '.$hexes[$i], 'hex' => $hexes[$i], 'enabled' => true]);
            $indx->slots()->create(['slot' => $i, 'farm_color_id' => $c->id, 'remaining_g' => 900, 'enabled' => true]);
        }

        // the map's colour file as MapColours makes it
        $report = json_decode((string) file_get_contents($dir.'/report.json'), true);
        $uuid = (string) Str::uuid();
        $rel = 'files/'.$uuid.'/original.3mf';
        File::ensureDirectoryExists(dirname(Storage::disk(ModelFile::DISK)->path($rel)));
        File::copy($dir.'/model.stl.design.3mf', Storage::disk(ModelFile::DISK)->path($rel));
        $user = User::factory()->create();
        $file = ModelFile::create(['uuid' => $uuid, 'owner_user_id' => $user->id, 'original_name' => 'map-barvy.3mf', 'ext' => '3mf', 'mime' => 'model/3mf', 'size_bytes' => 1, 'sha256' => '',
            'storage_path' => $rel, 'origin' => MapColours::ORIGIN, 'origin_ref' => (string) Str::uuid(), 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['notes' => ['method' => 'measured', 'print' => $report['notes']['print'] ?? []]]]);
        ProcessModelFile::dispatchSync($file->id);
        $file->refresh();
        $this->assertTrue(PaintedColors::painted($file), json_encode($file->colors));

        $t = microtime(true);
        $r = $this->actingAs($user)->postJson('/farm/orders', ['file' => $uuid])->assertCreated();
        $order = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $seconds = round(microtime(true) - $t, 1);
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, $order->error.' '.$order->error_detail.' '.json_encode($order->timings));
        $this->assertTrue($order->onePlate(), json_encode($order->timings));
        $quote = app(PreSliceQuote::class)->estimate($order, $indx, $order->material);
        $out = ['dir' => $dir, 'slice_s' => $seconds, 'sliced' => ['minutes' => $order->est_minutes, 'grams' => (float) $order->est_grams, 'changes' => $order->slice_result['changes'] ?? null,
            'filament_grams' => $order->slice_result['filament_grams'] ?? null], 'quote' => $quote, 'extra' => PaintedColors::extra($file), 'layers' => $file->colors['layers'] ?? null,
            'volume_mm3' => $file->volume_mm3, 'area_mm2' => $file->area_mm2, 'triangles' => $file->triangles];
        // the same map in one colour (its own solid) on the same machine: what the colours add
        $one = (string) Str::uuid();
        $oneRel = 'files/'.$one.'/original.stl';
        File::ensureDirectoryExists(dirname(Storage::disk(ModelFile::DISK)->path($oneRel)));
        File::copy($dir.'/model.stl', Storage::disk(ModelFile::DISK)->path($oneRel));
        $map = ModelFile::create(['uuid' => $one, 'owner_user_id' => $user->id, 'original_name' => 'map.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => 1, 'sha256' => '',
            'storage_path' => $oneRel, 'origin' => 'tool', 'origin_ref' => MapBuilder::KIND, 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['type' => 'place', 'notes' => ['method' => 'measured', 'print' => $report['notes']['print'] ?? []]]]);
        ProcessModelFile::dispatchSync($map->id);
        $r = $this->actingAs($user)->postJson('/farm/orders', ['file' => $one])->assertCreated();
        $plain = FarmOrder::where('token', basename($r->json('url')))->firstOrFail();
        $out['one_colour'] = ['status' => $plain->status, 'minutes' => $plain->est_minutes, 'grams' => (float) $plain->est_grams, 'quote' => app(PreSliceQuote::class)->estimate($plain, $indx, $plain->material),
            'volume_mm3' => $map->fresh()->volume_mm3, 'area_mm2' => $map->fresh()->area_mm2];
        // the colour quote once the colour file knows its map (MapColours::sourceOf): the map's own solid plus the tool changes
        $file->forceFill(['tool_params' => ['map' => $one] + (array) $file->tool_params])->save();
        $order->setRelation('modelFile', $file->fresh());
        $out['quote_linked'] = app(PreSliceQuote::class)->estimate($order, $indx, $order->material);
        $dest = (string) env('MAP_CALIBRATION_OUT', '');
        if ($dest !== '') {
            file_put_contents($dest, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        fwrite(STDERR, json_encode($out)."\n");
    }
}
