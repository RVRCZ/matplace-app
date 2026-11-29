<?php

namespace App\Engines\Generator;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * A light copy of a generator's coloured GLB, for the browser only (Roman, 28 Nov 2026: the colours of a bust came a
 * minute after "100 %" on a phone; Tripo's GLB is ~57 MB, of which 2 MB is the texture and the rest two million triangles).
 * gltfpack (npm, wasm) thins the mesh to `ratio` of its triangles keeping the UV seams, the texture byte for byte and the
 * coordinates (no quantisation, no extensions: the plain GLTFLoader reads it, the stored fit matrix still holds).
 * Bust F26-000216: 58.2 MB / 1 972 168 triangles → 4.6 MB / 98 608, the face, eyes and print the same (docs/AL.md §13.10).
 * Printing and the fit go on from the full file.
 */
class GlbLight
{
    /**
     * Writes the light copy to $dest; false when it is switched off, the tool is missing or it failed (the full GLB is used).
     * A failure is tried once more after a pause: a deploy's npm ci rewrites node_modules for some seconds, and a bust
     * generated just then read half a library.wasm (29 Nov 2026).
     */
    public function make(string $source, string $dest): bool
    {
        $c = (array) config('engines.glb_light');
        if (! ($c['enabled'] ?? false) || ! is_file($source) || (string) ($c['cli'] ?? '') === '') {
            return false;
        }
        if ($this->run($c, $source, $dest)) {
            return true;
        }
        Sleep::for((int) ($c['retry_s'] ?? 20))->seconds();

        return $this->run($c, $source, $dest);
    }

    private function run(array $c, string $source, string $dest): bool
    {
        $cli = (string) $c['cli'];
        if (! is_file($cli)) {
            Log::warning('Light GLB failed', ['source' => $source, 'error' => 'gltfpack is missing: '.$cli]);

            return false;
        }
        try {
            $r = Process::timeout((int) ($c['timeout'] ?? 120))->run([(string) ($c['node'] ?? 'node'), $cli, '-i', $source, '-o', $dest,
                '-si', (string) ($c['ratio'] ?? 0.05), '-noq', '-kn', '-km', '-ke']);
        } catch (Throwable $e) {
            Log::warning('Light GLB failed', ['source' => $source, 'error' => $e->getMessage()]);
            @unlink($dest);

            return false;
        }
        if (! $r->successful() || ! is_file($dest) || filesize($dest) < 1000 || filesize($dest) >= filesize($source)) {
            Log::warning('Light GLB failed', ['source' => $source, 'exit' => $r->exitCode(), 'error' => mb_substr($r->errorOutput().$r->output(), 0, 500)]);
            @unlink($dest);

            return false;
        }

        return true;
    }
}
