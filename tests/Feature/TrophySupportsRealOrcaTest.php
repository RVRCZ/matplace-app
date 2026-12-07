<?php

namespace Tests\Feature;

use App\Domain\Tools\ModelPainter;
use App\Engines\Contracts\Slicer;
use App\Engines\Repair\PythonTool;
use App\Jobs\PrepareFarmOrder;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The acceptance of docs/AX.md §23 with the real OrcaSlicer 2.5 on Roman's PC (ORCA_LOCAL = its orca-slicer.exe; skipped
 * elsewhere): the cyclist trophy with both lines on its square base, painted gold on black, ordered on a Kobra X profile and
 * sliced the farm's way (PrepareFarmOrder, one plate of two filaments). TROPHY_SUPPORTS_OUT names a folder the G-code, the 3MF and the
 * numbers go to (the comparison of before and after).
 */
final class TrophySupportsRealOrcaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_cyclist_trophy_sliced_by_the_real_orca(): void
    {
        $exe = (string) env('ORCA_LOCAL', '');
        if ($exe === '' || ! is_file($exe) || ! app(PythonTool::class)->available()) {
            $this->markTestSkipped('ORCA_LOCAL not set: the real slice runs on Roman\'s PC only');
        }
        $out = (string) env('TROPHY_SUPPORTS_OUT', sys_get_temp_dir().'/trophy_supports');
        @mkdir($out, 0777, true);
        $work = sys_get_temp_dir().'/mp_tsup_'.uniqid();
        config(['engines.generator' => 'fake', 'engines.repair' => 'trimesh', 'farm.slice_on_demand' => true, 'farm.quote_before_slice' => true, 'farm.public' => true,
            'engines.slicer' => 'orca', 'engines.orca.bin' => $exe, 'engines.orca.bin_toolchanger' => $exe, 'engines.orca.xvfb' => false, 'engines.orca.cache' => false,
            'engines.orca.work_dir' => $work, 'engines.orca.timeout' => 900]);
        $this->app->forgetInstance(Slicer::class);
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->withoutMiddleware(ThrottleRequests::class);
        $user = User::factory()->create();

        // a Kobra X (the machine of F26-000246) with its changer, black and silk gold loaded, the farm's tree supports from the bed at 25°
        $x = FarmPrinter::where('key', 'kobra-s1-01')->firstOrFail();
        [$runner] = FarmAgent::issue('test agent');
        $x->update(['name' => 'Kobra X test', 'machine_profile' => 'machine_kobrax.json', 'bed_x' => 260, 'bed_y' => 260, 'bed_z' => 260, 'machine_overrides' => [],
            'mode' => FarmPrinter::MODE_AGENT, 'farm_agent_id' => $runner->id, 'last_seen_at' => now(), 'state' => FarmPrinter::STATE_IDLE]);
        $silk = fn (string $name) => FarmColor::whereHas('material', fn ($m) => $m->where('code', 'PLA')->where('finish', 'silk'))->where('name', $name)->orderBy('id')->get()->first(fn (FarmColor $c) => ! $c->isPatterned());
        $slots = $x->slots()->orderBy('slot')->get();
        $slots[0]->update(['farm_color_id' => $silk('černá')->id, 'remaining_g' => 900, 'enabled' => true]);
        $slots[1]->update(['farm_color_id' => $silk('zlatá')->id, 'remaining_g' => 900, 'enabled' => true]);
        foreach ($slots->slice(2) as $rest) {
            $rest->update(['farm_color_id' => null, 'enabled' => false, 'remaining_g' => 0]);
        }

        $r = $this->actingAs($user)->postJson('/api/trophy/make', ['figure' => 'cyclist', 'name' => 'Jan Novák', 'dedication' => 'Okresní přebor 2026', 'style' => 'smooth', 'target_mm' => 120, 'figure_color' => 'gold']);
        $this->assertSame(201, $r->status(), $r->getContent());
        $file = ModelFile::where('uuid', $r->json('file.uuid'))->firstOrFail();
        $this->assertTrue($file->refresh()->isReady());
        $twin = ModelPainter::twinOf($file)->refresh();
        $this->assertTrue($twin->isReady());
        $o = $this->actingAs($user)->postJson('/api/trophy/order', ['file' => $file->uuid, 'color' => 'gold'])->assertCreated();
        $order = FarmOrder::where('token', basename($o->json('url')))->firstOrFail();
        $this->assertTrue($order->isByParts());
        $order->forceFill(['status' => FarmOrder::STATUS_UPLOADED, 'stage' => 'checking'])->save();
        app()->call([new PrepareFarmOrder($order->id), 'handle']);
        $order->refresh();
        $this->assertSame(FarmOrder::STATUS_SLICED, $order->status, (string) $order->error.' '.(string) $order->error_detail.' '.json_encode($order->timings));

        $disk = Storage::disk('farm');
        copy($disk->path($order->gcode_path), $out.'/trophy.gcode');
        if ($disk->exists($order->dir().'/plate.3mf')) {
            copy($disk->path($order->dir().'/plate.3mf'), $out.'/plate.3mf');
        }
        copy($twin->absolutePath(), $out.'/twin.3mf');
        file_put_contents($out.'/order.json', json_encode([
            'grams' => $order->est_grams, 'minutes' => $order->est_minutes, 'supports_used' => $order->supports_used, 'one_plate' => $order->onePlate(),
            'process' => $order->slice_params['overrides']['process'] ?? null, 'plinth_mm' => $file->tool_params['plinth_mm'] ?? null, 'pedestal_h_mm' => $file->tool_params['pedestal_h_mm'] ?? null,
            'bbox' => $file->bbox, 'timings' => $order->timings,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
}
