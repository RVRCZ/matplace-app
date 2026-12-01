<?php

namespace App\Domain\Tools;

/**
 * Where a model is cut for a print bed: a 1:1 port of plan() in engines/python/edit_tool.py, so the giant statue page can
 * draw the cutting planes at every move of the height slider without starting Python (tested against the tool on three boxes).
 * Every piece is judged as it will be printed, laid on its largest cut face, so the cut axis becomes its height. Fewest cuts
 * first, then fewest pieces, then the biggest pieces.
 */
final class CutPlanner
{
    /**
     * @param  array{0: float, 1: float, 2: float}  $ext  the model's extents x, y, z in mm
     * @param  array{0: float, 1: float, 2: float}  $bed  the usable bed x, y, z in mm
     * @return array{x: list<float>, y: list<float>, z: list<float>}|null null when no number of cuts up to $maxK per axis fits
     */
    public static function planes(array $ext, array $bed, int $maxK = 9): ?array
    {
        [$ex, $ey, $ez] = array_map('floatval', array_values($ext));
        $best = null;
        for ($kx = 1; $kx <= $maxK; $kx++) {
            for ($ky = 1; $ky <= $maxK; $ky++) {
                for ($kz = 1; $kz <= $maxK; $kz++) {
                    $k = [$kx, $ky, $kz];
                    if (! self::judge($k, [$ex, $ey, $ez], array_values($bed))) {
                        continue;
                    }
                    $key = [$kx - 1 + $ky - 1 + $kz - 1, $kx * $ky * $kz, -min($ex / $kx, $ey / $ky, $ez / $kz)];
                    if ($best === null || self::less($key, $best[0])) {
                        $best = [$key, $k];
                    }
                }
            }
        }
        if ($best === null) {
            return null;
        }
        $planes = [];
        foreach (['x', 'y', 'z'] as $i => $axis) {
            $planes[$axis] = [];
            for ($j = 1; $j < $best[1][$i]; $j++) {
                $planes[$axis][] = round([$ex, $ey, $ez][$i] * $j / $best[1][$i], 2);
            }
        }

        return $planes;
    }

    /** The number of pieces the planes make (cells; empty ones of the real model are dropped by the tool). */
    public static function cells(array $planes): int
    {
        return (count($planes['x']) + 1) * (count($planes['y']) + 1) * (count($planes['z']) + 1);
    }

    /** Does a piece of the cell's size fit the bed, laid on its largest cut face? */
    private static function judge(array $k, array $ext, array $bed): bool
    {
        [$ux, $uy, $uz] = $bed;
        $fits = fn (float $w, float $d, float $h): bool => $h <= $uz + 1e-6 && (($w <= $ux + 1e-6 && $d <= $uy + 1e-6) || ($w <= $uy + 1e-6 && $d <= $ux + 1e-6));
        $cell = [$ext[0] / $k[0], $ext[1] / $k[1], $ext[2] / $k[2]];
        $cut = array_values(array_filter([0, 1, 2], fn ($i) => $k[$i] > 1));
        if (! $cut) {
            return $fits($cell[0], $cell[1], $cell[2]);
        }
        $down = $cut[0];
        foreach ($cut as $i) {
            if ($cell[($i + 1) % 3] * $cell[($i + 2) % 3] > $cell[($down + 1) % 3] * $cell[($down + 2) % 3]) {
                $down = $i;
            }
        }
        $others = array_values(array_filter([0, 1, 2], fn ($j) => $j !== $down));

        return $fits($cell[$others[0]], $cell[$others[1]], $cell[$down]);
    }

    /** Tuple comparison, as Python's. */
    private static function less(array $a, array $b): bool
    {
        foreach ($a as $i => $v) {
            if ($v != $b[$i]) {
                return $v < $b[$i];
            }
        }

        return false;
    }
}
