<?php

namespace Tests\Feature;

use App\Engines\Generator\GlbLight;
use App\Models\ModelFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * The light copy of a generator's coloured GLB (Roman, 28 Nov 2026: a phone waited a minute for 57 MB): gltfpack thins the
 * mesh keeping the texture and the coordinates, the browser gets raw.light.glb, printing and the fit stay on raw.glb.
 */
class GlbLightTest extends TestCase
{
    use RefreshDatabase;

    private string $cli;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->cli = tempnam(sys_get_temp_dir(), 'gltfpack');
        config(['engines.glb_light' => ['enabled' => true, 'node' => 'node', 'cli' => $this->cli, 'ratio' => 0.05, 'timeout' => 30]]);
    }

    public function test_the_mesh_is_thinned_keeping_the_texture_and_the_coordinates(): void
    {
        $src = tempnam(sys_get_temp_dir(), 'glb');
        file_put_contents($src, str_repeat('g', 50_000));
        $dest = $src.'.light.glb';
        Process::fake(function (PendingProcess $p) {
            $args = (array) $p->command;
            file_put_contents($args[array_search('-o', $args, true) + 1], str_repeat('l', 4_000));

            return Process::result();
        });

        $this->assertTrue(app(GlbLight::class)->make($src, $dest));
        $this->assertSame(4_000, filesize($dest));
        Process::assertRan(fn (PendingProcess $p) => array_slice((array) $p->command, 0, 2) === ['node', $this->cli]
            && in_array('-si', (array) $p->command, true) && in_array('0.05', (array) $p->command, true)
            // no quantisation and no extensions: the plain GLTFLoader reads it and the stored fit matrix still holds
            && in_array('-noq', (array) $p->command, true) && ! in_array('-c', (array) $p->command, true));
    }

    public function test_a_failure_or_a_missing_tool_leaves_the_full_glb(): void
    {
        $src = tempnam(sys_get_temp_dir(), 'glb');
        file_put_contents($src, str_repeat('g', 50_000));
        Process::fake(fn () => Process::result(exitCode: 1, errorOutput: 'bad glb'));
        $this->assertFalse(app(GlbLight::class)->make($src, $src.'.light.glb'));
        $this->assertFileDoesNotExist($src.'.light.glb');
        Process::assertRanTimes(fn () => true, 2);

        config(['engines.glb_light.cli' => sys_get_temp_dir().'/no-such-gltfpack.js']);
        $this->assertFalse(app(GlbLight::class)->make($src, $src.'.light.glb'));
        config(['engines.glb_light.enabled' => false, 'engines.glb_light.cli' => $this->cli]);
        $this->assertFalse(app(GlbLight::class)->make($src, $src.'.light.glb'));
    }

    /** 29 Nov 2026: a bust was generated in the second a deploy's npm ci was rewriting gltfpack's library.wasm. */
    public function test_a_failure_during_a_deploy_is_tried_once_more(): void
    {
        $src = tempnam(sys_get_temp_dir(), 'glb');
        file_put_contents($src, str_repeat('g', 50_000));
        $runs = 0;
        Process::fake(function (PendingProcess $p) use (&$runs) {
            if (++$runs === 1) {
                return Process::result(exitCode: 1, errorOutput: 'section (code 10, "Code") extends past end of the module');
            }
            $args = (array) $p->command;
            file_put_contents($args[array_search('-o', $args, true) + 1], str_repeat('l', 4_000));

            return Process::result();
        });

        $this->assertTrue(app(GlbLight::class)->make($src, $src.'.light.glb'));
        $this->assertSame(2, $runs);
        Sleep::assertSleptTimes(1);
    }

    public function test_the_browser_gets_the_light_copy_and_the_full_one_stays_for_the_fit(): void
    {
        Storage::fake('models');
        $f = ModelFile::factory()->create(['origin' => 'generated']);
        $f->forceFill(['stl_path' => $f->dir().'/model.stl'])->save();
        Storage::disk('models')->put($f->stl_path, 'solid x');
        Storage::disk('models')->put($f->dir().'/raw.glb', str_repeat('g', 300));
        $this->get(route('api.files.glb', $f->uuid))->assertOk()->assertHeader('Content-Length', '300');

        Storage::disk('models')->put($f->dir().'/raw.light.glb', str_repeat('l', 30));
        $f->refresh();
        $this->assertStringEndsWith('raw.light.glb', (string) $f->previewGlbPath());
        $this->assertStringEndsWith('raw.glb', (string) $f->glbPath());
        $this->get(route('api.files.glb', $f->uuid))->assertOk()->assertHeader('Content-Length', '30');
        // the offer is by the size of what is sent
        config(['ai.glb_preview_max_bytes' => 100]);
        $this->assertTrue($f->glbOffered());
    }
}
