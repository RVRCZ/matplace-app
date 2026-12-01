<?php

namespace Tests\Feature;

use App\Domain\Files\ProcessingTime;
use App\Engines\Mesh\PreviewMesh;
use App\Engines\Mesh\StlFile;
use App\Engines\Repair\PythonTool;
use App\Engines\Repair\ScriptRunner;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\User;
use Database\Seeders\FarmSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What the browser shows of a big mesh (docs/AL.md §14.11): a light copy with the same colours by triangle ranges, on the
 * order page and in the calculator; the file itself, its size and its download stay the original. The threshold is lowered
 * here so the painted cubes (2 400 triangles) are "big".
 */
final class PreviewMeshTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $cache;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('models');
        Storage::fake('farm');
        Mail::fake();
        $this->seed(FarmSeeder::class);
        $this->user = User::factory()->create();
        $this->cache = sys_get_temp_dir().'/mp_preview_'.uniqid();
        $this->settings(['preview_above' => 1000, 'preview_target' => 1000]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cache);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $mesh */
    private function settings(array $mesh): void
    {
        config(['engines.mesh' => array_merge((array) config('engines.mesh'), ['preview_cache' => $this->cache], $mesh)]);
        $this->app->forgetInstance(PreviewMesh::class);
    }

    private function upload(): ModelFile
    {
        $path = sys_get_temp_dir().'/mp_preview_'.uniqid().'.3mf';
        copy(base_path('tests/fixtures/painted-two-bodies.3mf'), $path);
        $uuid = $this->actingAs($this->user)->postJson('/api/uploads', ['file' => new UploadedFile($path, 'painted.3mf', null, null, true)])->assertCreated()->json('file.uuid');

        return ModelFile::where('uuid', $uuid)->firstOrFail();
    }

    public function test_a_big_painted_file_is_shown_in_a_light_copy_with_its_colours_and_stays_itself(): void
    {
        $file = $this->upload();
        $this->assertSame(2400, $file->triangles);
        $this->assertCount(1, glob($this->cache.'/*.stl') ?: [], 'made right after the file was processed');

        $api = $this->getJson('/api/files/'.$file->uuid)->assertOk()->json('file');
        $this->assertStringContainsString('/view.stl?v=', $api['view_url']);
        $r = $this->get($api['view_url'])->assertOk();
        $light = $r->baseResponse->getFile()->getPathname();
        $n = StlFile::binaryCount($light);
        $this->assertGreaterThan(100, $n);
        $this->assertLessThan(1900, $n);
        $groups = json_decode((string) $r->headers->get('X-Groups'), true);
        $this->assertSame(array_column($file->colors['groups'], 'hex'), array_column($groups, 'hex'));
        $this->assertSame(0, $groups[0]['from']);
        $this->assertSame($groups[0]['to'], $groups[1]['from']);
        $this->assertSame($n, $groups[2]['to'], 'the ranges cover the copy');
        $this->assertSame((string) filesize($light), $r->headers->get('X-Mesh-Bytes'));
        // the same box as the model, the size on show does not change
        [$lo, $hi] = StlFile::bounds($light);
        [$lo0, $hi0] = StlFile::bounds($file->absoluteStlPath());
        foreach ([0, 1, 2] as $k) {
            $this->assertEqualsWithDelta($lo0[$k], $lo[$k], 0.01);
            $this->assertEqualsWithDelta($hi0[$k], $hi[$k], 0.01);
        }
        // a red triangle of the copy lies on the red cube (x 30..45), a green one on the green
        $x = fn (array $g) => unpack('g', (string) file_get_contents($light, false, null, 84 + 50 * $g['from'] + 12, 4))[1];
        $this->assertGreaterThan(29, $x($groups[1]));
        $this->assertLessThan(21, $x($groups[0]));

        // the pieces of the order page in the same copy
        $pieces = json_decode((string) $this->get('/api/files/'.$file->uuid.'/pieces.stl')->assertOk()->headers->get('X-Pieces'), true);
        $this->assertSame(['color_1', 'color_2', 'color_3'], array_column($pieces, 'name'));
        $this->assertSame([$groups[2]['from'], $groups[2]['to']], $pieces[2]['tris']);

        // the download, the groups of the file and its numbers are the original's
        $this->assertSame((string) filesize($file->absoluteStlPath()), $this->get('/api/files/'.$file->uuid.'/model.stl')->assertOk()->headers->get('Content-Length'));
        $this->assertSame(2400, $api['triangles']);
        $this->assertSame(2400, $api['groups'][2]['to']);
    }

    public function test_the_browser_keeps_the_mesh_and_an_unchanged_one_is_answered_without_it(): void
    {
        $file = $this->upload();
        $view = '/api/files/'.$file->uuid.'/view.stl';
        $first = $this->get($view)->assertOk();
        $this->assertStringContainsString('private', (string) $first->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $first->headers->get('Cache-Control'));
        $etag = (string) $first->headers->get('ETag');
        $this->assertNotSame('', $etag);
        $this->get($view, ['If-None-Match' => $etag])->assertStatus(304);
        // as nginx sends it on after compressing the answer
        $this->get($view, ['If-None-Match' => 'W/'.$etag])->assertStatus(304);
        $this->assertStringContainsString('max-age=604800', (string) $this->get($view.'?v=1')->headers->get('Cache-Control'));
    }

    public function test_an_order_shows_the_light_copy_and_its_address_changes_only_with_the_mesh(): void
    {
        $file = $this->upload();
        config(['farm.public' => true]);
        $url = $this->actingAs($this->user)->postJson('/farm/orders', ['file' => $file->uuid, 'colors' => 'one'])->assertCreated()->json('url');
        $order = FarmOrder::where('token', basename($url))->firstOrFail();
        $state = $this->getJson('/farm/orders/'.$order->token.'/status')->assertOk()->json();
        $shown = $this->get($state['model_url'])->assertOk()->baseResponse->getFile()->getPathname();
        $this->assertLessThan(1900, StlFile::binaryCount($shown));
        $this->travel(5)->seconds();
        $order->refresh()->touch();
        $this->assertSame($state['model_url'], $this->getJson('/farm/orders/'.$order->token.'/status')->json('model_url'), 'another change of the order loads no mesh again');
    }

    public function test_small_meshes_designs_of_the_tools_and_meshes_without_a_copy_are_shown_as_they_are(): void
    {
        $file = $this->upload();
        $original = realpath((string) $file->absoluteStlPath());
        $shown = fn () => realpath($this->get('/api/files/'.$file->uuid.'/view.stl')->assertOk()->baseResponse->getFile()->getPathname());

        // a design of a tool: its colours are told by the numbers of its triangles
        $file->forceFill(['origin' => 'tool', 'origin_ref' => 'charm'])->save();
        $this->assertSame($original, $shown());
        $this->assertNull($this->getJson('/api/files/'.$file->uuid)->json('file.view_url'));
        $file->forceFill(['origin' => 'upload', 'origin_ref' => null])->save();
        $this->assertNotSame($original, $shown());

        // switched off, or small
        $this->settings(['preview_above' => 0]);
        $this->assertSame($original, $shown());
        $this->settings(['preview_above' => 5000]);
        $this->assertSame($original, $shown());

        // the tool fails: the mesh itself, and it is not tried again
        File::deleteDirectory($this->cache);
        $this->settings(['preview_above' => 1000, 'preview_target' => 1000]);
        $failing = new class implements ScriptRunner
        {
            public int $calls = 0;

            public function runScript(string $script, array $args, int $timeout = 90): array
            {
                $this->calls++;

                return ['ok' => false, 'reason' => 'failed'];
            }
        };
        $this->app->instance(PreviewMesh::class, new PreviewMesh($failing, (array) config('engines.mesh')));
        $this->assertSame($original, $shown());
        $this->assertSame($original, $shown());
        $this->assertSame(1, $failing->calls);
        $this->assertSame(2400, json_decode((string) $this->get('/api/files/'.$file->uuid.'/pieces.stl')->assertOk()->headers->get('X-Pieces'), true)[2]['tris'][1]);
    }

    public function test_the_tool_keeps_the_ranges_one_after_another(): void
    {
        // with the library that collapses edges or without it (the grid)
        $file = $this->upload();
        $out = $this->cache.'/direct.stl';
        $r = app(PythonTool::class)->runScript('preview_tool.py', [$file->absoluteStlPath(), $out, '1000', '[[0,1156],[1156,2356],[2356,2400]]'], 60);
        $this->assertTrue($r['ok'], (string) json_encode($r));
        $this->assertContains($r['way'], ['edges', 'cells']);
        $this->assertSame(0, $r['ranges'][0][0]);
        $this->assertSame($r['ranges'][0][1], $r['ranges'][1][0]);
        $this->assertSame($r['ranges'][1][1], $r['ranges'][2][0]);
        $this->assertSame($r['after'], $r['ranges'][2][1]);
        $this->assertSame($r['after'], StlFile::binaryCount($out));
        $this->assertSame('small_enough', app(PythonTool::class)->runScript('preview_tool.py', [$file->absoluteStlPath(), $out, '5000'], 60)['reason']);
    }

    public function test_the_wait_is_told_from_files_like_it_and_not_guessed(): void
    {
        $file = $this->upload();
        $this->assertNull(ProcessingTime::expected($file), 'one file says nothing');
        foreach ([6.0, 8.0, 20.0] as $seconds) {
            $file->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'timings' => ['started' => 1000.0, 'finished' => 1000.0 + $seconds]])->save();
        }
        $file->forceFill(['timings' => null])->save();
        Cache::flush();
        $this->assertSame(8, ProcessingTime::expected($file));
        $this->assertNull($this->getJson('/api/files/'.$file->uuid)->json('file.eta_s'), 'ready: nothing to wait for');
        $file->forceFill(['status' => ModelFile::STATUS_PROCESSING])->save();
        $this->assertSame(8, $this->getJson('/api/files/'.$file->uuid)->json('file.eta_s'));
        $file->size_bytes *= 50;
        $this->assertNull(ProcessingTime::expected($file), 'a file of another size');
    }
}
