<?php

namespace App\Domain\Farm;

use App\Domain\Calculation\RoughEstimator;
use App\Domain\Tools\TrophySeries;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Support\NextStep;
use App\Support\PricesShown;

/** A finished product at a given size has one price, independent of printer, colour and subsequent slicing. */
final class ProductPrice
{
    public const MINIMUM = 49;

    /** CZK per pet by longest side, including base. At 99 CZK shipping, 349 + 99 < 90% of 499 and 709 + 99 < 90% of 899. */
    public const PET_CAPS = [120 => 349, 150 => 690, 200 => 709, 250 => 1490];

    public function __construct(private RoughEstimator $rough, private FarmSettings $settings, private StatuePrice $statues) {}

    public static function enabled(): bool
    {
        return (bool) config('farm.product_pricing');
    }

    public static function shown(): bool
    {
        return self::enabled() && NextStep::mode() === NextStep::FARM && ! PricesShown::hidden();
    }

    /** Integer tenths. Each threshold adds one crown per gram only below that threshold. Round once per order. */
    public static function total(float $grams): int
    {
        $weight = (int) round($grams * 10);
        $tenths = 4 * $weight;
        foreach ([10, 25, 50, 100, 150, 250] as $limit) {
            $tenths += min($weight, 10 * $limit);
        }

        return max(self::MINIMUM, intdiv($tenths + 5, 10));
    }

    /** Same standard PLA geometry estimate as PreSliceQuote, with a fixed allowance for automatic supports. */
    private function weight(float $volume, ?float $area, float $scale): float
    {
        $estimate = $this->rough->estimate($volume, $area, 'PLA', 'standard', $this->settings->infillFor('standard'), false, $scale);
        $factor = 1 + ((float) config('pricing.rough.support_factor', 1.12) - 1) * (float) config('farm.quote.supports_unknown', 0.5);

        return max(0.1, $estimate['grams'] * $factor);
    }

    private static function petCap(float $mm): int
    {
        // The slider steps by 5 mm. An order leaves scale at 1 within 0.5% and otherwise rounds it to 3 decimals.
        $step = round($mm / 5) * 5;
        if (abs($step - $mm) <= max(0.15, $mm * 0.005)) {
            $mm = $step;
        }
        $from = array_key_first(self::PET_CAPS);
        $price = self::PET_CAPS[$from];
        if ($mm <= $from) {
            return $price;
        }
        foreach (self::PET_CAPS as $to => $next) {
            if ($to === $from) {
                continue;
            }
            // Continue the last slope if the order page scales beyond the tool's 250 mm slider.
            if ($mm <= $to || $to === array_key_last(self::PET_CAPS)) {
                return (int) round($price + ($next - $price) * ($mm - $from) / ($to - $from));
            }
            $from = $to;
            $price = $next;
        }

        return $price;
    }

    /**
     * A bust never costs more than the statue tier of its HEIGHT (`statue_prices`: 10 cm 490, 15 cm 690, 20 cm 990, 25 cm 1 490 Kč;
     * Roman, 19 Dec 2026): its shoulders are wider than it is tall and it is heavy, so by weight a bust of 19 cm came to 2 700 Kč
     * and nobody ordered one. Taller than the last tier: no limit, the weight decides. Null as well when no tiers are set.
     */
    private function bustCap(float $heightMm): ?int
    {
        foreach ($this->statues->tiers() as [$upTo, $price]) {
            if ($heightMm <= $upTo * (1 + StatuePrice::TOLERANCE) + 1e-6) {
                return (int) round($price);
            }
        }

        return null;
    }

    /** The limit of one piece of this kind at this scale: a pet by its longest side, a bust by its height, nothing else. */
    private function cap(string $kind, ModelFile $file, float $scale): ?int
    {
        $box = (array) $file->bbox;
        $longest = max($box ?: [0]) * $scale;
        if ($kind === 'pet') {
            return $longest > 0 ? self::petCap($longest) : null;
        }
        $height = (float) ($box['z'] ?? 0) * $scale;

        return $kind === 'bust' && $height > 0 ? $this->bustCap($height) : null;
    }

    /** Apply the limit before the quantity discount. The physical estimate still drives shipping and stock. */
    private static function pricedUnit(float $grams, ?int $cap): float
    {
        if ($cap === null || self::total($grams) <= $cap) {
            return $grams;
        }
        // Find the last tenth of a gram covered by this price, using the same rounding and tiers as total().
        $low = 0;
        $high = (int) round($grams * 10);
        while ($high - $low > 1) {
            $mid = intdiv($low + $high, 2);
            if (self::total($mid / 10) <= $cap) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }

        return $low / 10;
    }

    /** Only product totals travel to the browser. Index zero is one piece. */
    public function totals(float $volume, ?float $area, float $scale = 1, ?int $cap = null): array
    {
        if ($volume <= 0) {
            return [];
        }
        $grams = self::pricedUnit($this->weight($volume, $area, $scale), $cap);

        return array_map(fn ($n) => self::total($grams * $n), range(1, PlateLayout::MAX_COPIES));
    }

    public function sizes(ModelFile $file): array
    {
        if (! $file->isReady() || ! self::shown() || ! in_array($kind = $this->statues->kindOf($file), ['pet', 'bust'], true)) {
            return [];
        }
        $longest = max((array) $file->bbox ?: [0]);
        if ($longest <= 0 || ! $file->volume_mm3) {
            return [];
        }
        $prices = [];
        foreach (range(30, 250, 5) as $mm) {
            // figure.ts resized() and Stage.leave(): the exact scale sent to the order.
            $scale = max(0.25, min(4, $mm / $longest));
            $scale = abs($scale - 1) < 0.005 ? 1 : round($scale, 3);
            $cap = $this->cap($kind, $file, $scale);
            $prices[$mm] = $this->totals($file->volume_mm3, $file->area_mm2, $scale, $cap);
        }

        return $prices;
    }

    public function forOrder(FarmOrder $order): ?array
    {
        if (! self::enabled() || $order->isGiant() || ! $order->modelFile) {
            return null;
        }
        if ($order->paid_at) {
            return isset($order->price['statue']['product_grams']) ? $order->price['statue'] : null;
        }

        return $this->forFile($order->modelFile, $order->isSeries() ? TrophySeriesPrice::count($order) : (int) $order->copies,
            (float) ($order->unit_scale ?: 1) * (float) ($order->scale ?: 1), $order->isSeries());
    }

    public function forFile(ModelFile $file, int $copies, float $scale = 1, bool $series = false): ?array
    {
        $source = TrophySeries::sourceOf($file);
        $kind = $source->origin === 'tool' && $source->origin_ref === 'charm' ? 'charm' : $this->statues->kindOf($source);
        if ($kind === 'figure' && $this->statues->trophyFigure($source) !== null) {
            $kind = 'trophy';
        }
        if (! in_array($kind, ['charm', 'trophy', 'pet', 'bust'], true) || $source->volume_mm3 <= 0 || $scale <= 0) {
            return null;
        }
        $copies = max(1, $copies);
        $unit = $this->weight($source->volume_mm3, $source->area_mm2, $scale);
        if ($series && $scale === 1.0 && isset($source->tool_params['trophy_piece']['series_unit_g'])) {
            $unit = (float) $source->tool_params['trophy_piece']['series_unit_g'];
        }
        $grams = round($unit * $copies, 1);
        $size = max((array) $source->bbox ?: [0]) * $scale;
        $cap = $series ? null : $this->cap((string) $kind, $source, $scale);
        $total = self::total(self::pricedUnit($unit, $cap) * $copies);

        return ['kind' => $series ? 'trophy_series' : $kind, 'copies' => $copies, 'unit' => round($total / $copies, 2),
            'size_mm' => round($size, 1), 'band_mm' => null,
            'product_grams' => $grams, 'unit_grams' => $unit, 'total' => $total];
    }
}
