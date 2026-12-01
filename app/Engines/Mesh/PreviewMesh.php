<?php

namespace App\Engines\Mesh;

use App\Engines\Repair\ScriptRunner;
use App\Models\ModelFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * What the browser shows of a big mesh (docs/AL.md §14.11): above config engines.mesh.preview_above triangles a light copy
 * of about preview_target (engines/python/preview_tool.py, 2 s for 1.4 M), kept in the folder preview_cache by the mesh's
 * path, size and time, so a mesh written again gets a new one. Only to look at: the slice, the price, the print and every
 * download take the mesh itself. A mesh that has no light copy (small, unreadable, the tool missing) is shown as it is.
 */
final class PreviewMesh
{
    /** Copies not looked at for this long are thrown away when a new one is made; a later look makes them again. */
    private const KEEP_DAYS = 14;

    public function __construct(private readonly ScriptRunner $python, private readonly array $config) {}

    /** Whether the mesh is big enough for a light copy (cheap: the count in the file's header). */
    public function wants(?string $path): bool
    {
        $above = (int) ($this->config['preview_above'] ?? 0);

        return $above > 0 && $path !== null && (int) (StlFile::binaryCount($path) ?? 0) > $above;
    }

    /**
     * A file the pages may show in its light copy: not a design of our tools, whose colours, pieces and faces are told by
     * the numbers of its triangles.
     */
    public function wantsFile(ModelFile $file): bool
    {
        return $file->isReady() && $file->origin !== 'tool' && (int) $file->triangles > (int) ($this->config['preview_above'] ?? 0)
            && (int) ($this->config['preview_above'] ?? 0) > 0 && $this->wants($file->absoluteStlPath());
    }

    /**
     * The light copy of `$path`, made now when there is none; null = show the mesh itself. `$ranges` ([[from, to], …] one
     * after another) are found again in the copy; `$target` triangles (the config's by default).
     *
     * @param  list<array{0: int, 1: int}>  $ranges
     * @return array{path: string, ranges: list<array{0: int, 1: int}>, triangles: int}|null
     */
    public function of(?string $path, array $ranges = [], ?int $target = null): ?array
    {
        $dir = (string) ($this->config['preview_cache'] ?? '');
        if ($dir === '' || $path === null || ! is_file($path) || ! $this->wants($path)) {
            return null;
        }
        $target = max(1000, $target ?? (int) $this->config['preview_target']);
        clearstatcache(true, $path);
        $key = md5(implode('|', [$path, filesize($path), filemtime($path), $target, json_encode($ranges)]));
        if (($known = $this->known($dir.'/'.$key)) !== null) {
            return $known ?: null;
        }
        // two pages ask at once (an order's parts, the upload's own job): one makes it, the others wait for it
        $lock = Cache::lock('preview-mesh:'.$key, 60);
        try {
            return $lock->block(25, fn () => ($this->known($dir.'/'.$key) ?? $this->make($path, $dir, $key, $ranges, $target)) ?: null);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The light copy of a model file with its painted colours' ranges (PaintedColors `groups`).
     *
     * @return array{path: string, groups: list<array<string, mixed>>|null}|null
     */
    public function ofFile(ModelFile $file): ?array
    {
        if (! $this->wantsFile($file)) {
            return null;
        }
        $groups = array_values(array_filter((array) (($file->colors['groups'] ?? null) ?: []), 'is_array'));
        $light = $this->of($file->absoluteStlPath(), array_map(fn ($g) => [(int) ($g['from'] ?? 0), (int) ($g['to'] ?? 0)], $groups));

        return $light === null ? null : ['path' => $light['path'],
            'groups' => $groups ? array_map(fn ($g, $r) => ['from' => $r[0], 'to' => $r[1]] + $g, $groups, $light['ranges']) : null];
    }

    /** @return array{path: string, ranges: list<array{0: int, 1: int}>, triangles: int}|false|null null = never made, false = cannot be made */
    private function known(string $base): array|false|null
    {
        $r = is_file($base.'.json') ? json_decode((string) @file_get_contents($base.'.json'), true) : null;
        if (! is_array($r)) {
            return null;
        }
        if (empty($r['ok'])) {
            return false;
        }
        if (! is_file($base.'.stl')) {
            return null;
        }
        if ((int) @filemtime($base.'.json') < time() - 86400) {
            @touch($base.'.json');   // still looked at: stays a while longer
        }

        return ['path' => $base.'.stl', 'ranges' => (array) ($r['ranges'] ?? []), 'triangles' => (int) ($r['after'] ?? 0)];
    }

    /** @return array{path: string, ranges: list<array{0: int, 1: int}>, triangles: int}|false */
    private function make(string $path, string $dir, string $key, array $ranges, int $target): array|false
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }
        $base = $dir.'/'.$key;
        $tmp = $base.'.'.getmypid().'.tmp';
        try {
            $r = $this->python->runScript('preview_tool.py', array_merge([$path, $tmp, (string) $target], $ranges ? [(string) json_encode($ranges)] : []), (int) ($this->config['preview_timeout'] ?? 60));
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'reason' => 'error', 'error' => $e->getMessage()];
        }
        // a colour so small that nothing of it is left would show its neighbours in a wrong colour: then the mesh itself
        $gone = array_filter((array) ($r['ranges'] ?? []), fn ($x) => ! is_array($x) || ($x[1] ?? 0) <= ($x[0] ?? 0));
        if (empty($r['ok']) || ! is_file($tmp) || count((array) ($r['ranges'] ?? [])) !== count($ranges) || $gone) {
            @unlink($tmp);
            Log::info('No light copy of a mesh', ['file' => basename($path), 'reason' => $gone ? 'colour_gone' : ($r['reason'] ?? 'unknown'), 'error' => mb_substr((string) ($r['error'] ?? ''), 0, 200)]);
            $r = ['ok' => false];
        } elseif (! @rename($tmp, $base.'.stl')) {
            @unlink($tmp);

            return false;
        }
        // the answer whole or not at all: another request may read it at any moment
        $json = $base.'.'.getmypid().'.json.tmp';
        if (@file_put_contents($json, (string) json_encode($r)) === false || ! @rename($json, $base.'.json')) {
            @unlink($json);
        }
        foreach (glob($dir.'/*.json') ?: [] as $old) {
            if ((int) @filemtime($old) < time() - self::KEEP_DAYS * 86400) {
                @unlink($old);
                @unlink(substr($old, 0, -5).'.stl');
            }
        }

        return $this->known($base) ?? false;
    }
}
