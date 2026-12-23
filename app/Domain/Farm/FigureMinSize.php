<?php

namespace App\Domain\Farm;

use App\Engines\Mesh\ThinSection;
use App\Models\ModelFile;

/**
 * The smallest size a figure made from a photo (pet, bust, figure) is offered and ordered in (docs/AL.md §10.16): the one where its
 * thinnest carrying place – a leg, a neck – is still farm.figure_min_section_mm thick. Measured once, when the file is processed
 * (`mesh_report.thin`); the coloured twin of a figure is followed to its source. A figure nobody measured is not limited.
 *
 * Why: F26-000280 (20 Dec 2026), a galloping horse 100 mm long with legs of 2 mm, printed solid, lost its legs when the supports were
 * broken off. Looser supports help a little; a thicker leg is what holds.
 */
final class FigureMinSize
{
    /** The page's slider: sizes of the longest side in mm (figure.blade, pet.blade; Maty::SIZE_*). */
    public const STEP = 5;

    public const MAX = 250;

    public function __construct(private readonly ThinSection $thin, private readonly StatuePrice $statues) {}

    public static function limit(): float
    {
        return (float) config('farm.figure_min_section_mm', 4.0);
    }

    /**
     * What ProcessModelFile adds to a figure's `mesh_report`: `thin` = the thinnest carrying place of the file as it is ([] for anything else,
     * with the switch off, or when nobody could measure).
     *
     * @return array{thin?: array{mm: float, z: float, longest: float}}
     */
    public function measured(ModelFile $file, string $stlPath): array
    {
        if (self::limit() <= 0 || $file->origin !== 'generated' || ! in_array($this->statues->kindOf($file), StatuePrice::KINDS, true)) {
            return [];
        }
        $thin = $this->thin->measure($stlPath, (float) ($file->baseHeightMm() ?? 0));

        return $thin ? ['thin' => $thin] : [];
    }

    /** The thinnest carrying place of the file at its own size, mm (null: not measured). */
    public static function thinMm(?ModelFile $file): ?float
    {
        for ($hops = 0; $file && $hops < 5; $hops++) {
            $mm = $file->mesh_report['thin']['mm'] ?? null;
            if (is_numeric($mm) && (float) $mm > 0) {
                return (float) $mm;
            }
            if ($file->origin !== 'paint' || ! $file->origin_ref) {
                return null;
            }
            $file = ModelFile::where('uuid', (string) $file->origin_ref)->first();
        }

        return null;
    }

    /** The smallest scale of the file the farm prints (null: no limit). Never above the scale that gives the slider's largest size. */
    public static function scale(?ModelFile $file): ?float
    {
        $thin = self::thinMm($file);
        $limit = self::limit();
        if ($thin === null || $limit <= 0 || $thin >= $limit) {
            return null;
        }
        $longest = (float) max((array) $file->bbox ?: [0]);
        $most = $longest > 0 ? self::MAX / $longest : INF;

        return max(1.0, min($limit / $thin, $most));
    }

    /**
     * The smallest size the page offers: the longest side in mm, a step of the slider (null: no limit; never above the slider's end,
     * where a figure with legs too thin even there is still offered, in its largest size only).
     */
    public static function mm(?ModelFile $file): ?int
    {
        $scale = self::scale($file);
        $longest = $file ? (float) max((array) $file->bbox ?: [0]) : 0.0;
        if ($scale === null || $longest <= 0) {
            return null;
        }

        return (int) min(self::MAX, ceil($longest * $scale / self::STEP - 1e-6) * self::STEP);
    }

    /** The scale an order of this file is kept with: the one asked for, raised to the smallest the farm prints (within the half per cent the order rounds by). */
    public static function held(?ModelFile $file, float $scale): float
    {
        $least = self::scale($file);

        return $least !== null && $scale < $least * 0.995 ? round($least, 3) : $scale;
    }
}
