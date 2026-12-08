<?php

namespace App\Domain\Farm;

use App\Engines\DTO\Dimensions;
use App\Models\FarmOrder;
use App\Models\ModelFile;

/**
 * Fixed prices of a series of trophies (/tools/trophy, two or more pieces; docs/AX.md §19, the owner 6 Dec 2026): the price of ONE
 * piece by the height of its figure, the setting `trophy_series_prices`, pairs [up to mm, CZK with VAT per piece], edited in the farm's
 * settings next to `statue_prices`. A series costs pieces × the band of its size, whatever the computation would say. The figure is
 * measured as StatuePrice measures a trophy (StatuePrice::trophyFigure: the height of the figure alone), so the taller base of a series
 * with its placing in front does not move it a band up. A figure taller than the last band, or no bands at all: no price (null), the
 * series goes to an inquiry.
 *
 * A single trophy costs the same band as one piece (StatuePrice::forOrder takes these bands for a trophy, Roman 8 Dec 2026), so a
 * series of n costs n × what one trophy costs.
 */
final class TrophySeriesPrice
{
    /** The setting the bands are kept in. */
    public const KEY = 'trophy_series_prices';

    /** Same tolerance as the statues: the slider says 120 mm, the made figure may measure a hair over it. */
    public const TOLERANCE = StatuePrice::TOLERANCE;

    public function __construct(private readonly FarmSettings $settings, private readonly StatuePrice $statues) {}

    /** @return list<array{0: float, 1: float}> valid pairs, smallest size first; empty = no series price */
    public function tiers(): array
    {
        $out = [];
        foreach ((array) $this->settings->get(self::KEY) as $pair) {
            if (is_array($pair) && count($pair) === 2 && is_numeric($pair[0] ?? null) && is_numeric($pair[1] ?? null) && $pair[0] > 0 && $pair[1] > 0) {
                $out[] = [(float) $pair[0], (float) $pair[1]];
            }
        }
        usort($out, fn ($a, $b) => $a[0] <=> $b[0]);

        return $out;
    }

    /**
     * The band a figure of this height falls into: [up to mm, CZK per piece], or null over the last band (or with no bands).
     *
     * @return array{0: float, 1: float}|null
     */
    public function bandFor(float $figureMm): ?array
    {
        foreach ($this->tiers() as [$upTo, $price]) {
            if ($figureMm <= $upTo * (1 + self::TOLERANCE) + 1e-6) {
                return [$upTo, $price];
            }
        }

        return null;
    }

    /**
     * What a series of `$pieces` pieces of this trophy costs: the height of its figure, the band and the price of one piece and of all.
     * Null when the file is no trophy or the farm has no band for its size.
     *
     * @return array{kind: string, size_mm: float, band_mm: float, unit: float, copies: int, total: float}|null
     */
    public function forFile(?ModelFile $file, int $pieces, float $scale = 1.0): ?array
    {
        // a trophy says (or is measured for) the height of its figure; a figure from a photo made without the trophy page is a statue
        // measured by its longest side, as the statue prices measure it
        $figure = $this->statues->trophyFigure($file)
            ?? ($file && $this->statues->kindOf($file) !== null && is_array($file->bbox) ? Dimensions::fromArray($file->bbox)->max() : null);
        if ($figure === null || $pieces < 1) {
            return null;
        }
        $size = $figure * $scale;
        $band = $this->bandFor($size);
        if ($band === null) {
            return null;
        }

        return ['kind' => 'trophy_series', 'size_mm' => round($size, 1), 'band_mm' => $band[0], 'unit' => $band[1], 'copies' => $pieces, 'total' => round($band[1] * $pieces, 2)];
    }

    /** The price of a series order (FarmOrder::isSeries): its pieces × the band of its figure; null for every other order. */
    public function forOrder(FarmOrder $order): ?array
    {
        if (! $order->isSeries()) {
            return null;
        }

        return $this->forFile($order->modelFile, self::count($order), (float) ($order->unit_scale ?: 1) * (float) ($order->scale ?: 1));
    }

    /** The pieces of a series order: the sum of the copies of its rows. */
    public static function count(FarmOrder $order): int
    {
        return (int) array_sum(array_map(fn ($p) => max(1, (int) ($p['copies'] ?? 1)), (array) ($order->series['pieces'] ?? [])));
    }
}
