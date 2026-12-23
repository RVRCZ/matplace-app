<?php

namespace App\Engines\Mesh;

use App\Engines\Repair\PythonTool;
use Illuminate\Support\Facades\Log;

/**
 * The thinnest place of a figure that carries the rest of it (engines/python/thin_tool.py, docs/AL.md §10.16): a leg under a body, a
 * neck under a head. A statue breaks there when its supports are broken off (F26-000280, 20 Dec 2026). Whatever goes wrong with the
 * measuring is "not known" and nothing is limited.
 */
final class ThinSection
{
    public function __construct(private readonly PythonTool $python) {}

    /**
     * @param  string  $modelPath  the figure standing as it is printed (STL)
     * @param  float  $baseMm  the height of its own base in the file's mm (0 = none: the plate is the ground)
     * @return ?array{mm: float, z: float, longest: float} the thickness there, its height and the model's longest side, all in the file's mm
     */
    public function measure(string $modelPath, float $baseMm = 0.0): ?array
    {
        if (! is_file($modelPath) || ! $this->python->available()) {
            return null;
        }
        try {
            $r = $this->python->runScript('thin_tool.py', ['thin', $modelPath, (string) round(max(0.0, $baseMm), 2)], (int) config('farm.figure_min_section_timeout', 60));
        } catch (\Throwable $e) {
            Log::warning('The thinnest place of a figure was not measured, no size is held back', ['file' => basename(dirname($modelPath)), 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        if (($r['ok'] ?? false) !== true || ! is_numeric($r['thin_mm'] ?? null) || (float) $r['thin_mm'] <= 0 || (float) ($r['longest_mm'] ?? 0) <= 0) {
            return null;
        }

        return ['mm' => round((float) $r['thin_mm'], 2), 'z' => round((float) ($r['z_mm'] ?? 0), 1), 'longest' => round((float) $r['longest_mm'], 1)];
    }
}
