<?php

namespace App\Domain\Farm;

use App\Engines\DTO\Dimensions;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Support\Money;
use App\Support\NextStep;

/**
 * Price bands of the key ring / charm made from a picture (/tools/charm), by the model's longest side: the setting
 * `charm_prices`, pairs [up to mm, CZK with VAT per piece], the same shape as `statue_prices` (StatuePrice) and edited next to it
 * in the farm settings. It ships EMPTY: with no band saved nothing here applies and the order is priced by the computed price,
 * exactly as before. The page shows the band's amount and the order charges it, so they are one number (Roman, 1 Dec 2026).
 *
 * Two rules differ from the statues on purpose. The band price is charged as set, not "the higher of band and computed": the page
 * can not know the computed price before the model is sliced, and a shown price must be the charged one. And a piece over the last
 * band is not floored, it keeps the computed price it has today.
 */
final class CharmPrice
{
    /** The tool kind of a model made on /tools/charm (ModelFile.origin_ref, origin `tool`). */
    public const KIND = 'charm';

    /** Same tolerance as the statues (StatuePrice::TOLERANCE): the slicer measures a piece a little over what the page showed. */
    public const TOLERANCE = StatuePrice::TOLERANCE;

    public function __construct(private readonly FarmSettings $settings) {}

    /** @return list<array{0: float, 1: float}> valid pairs, smallest size first; empty = no bands, nothing changes */
    public function tiers(): array
    {
        $out = [];
        foreach ((array) $this->settings->get('charm_prices') as $pair) {
            if (is_array($pair) && count($pair) === 2 && is_numeric($pair[0] ?? null) && is_numeric($pair[1] ?? null) && $pair[0] > 0 && $pair[1] > 0) {
                $out[] = [(float) $pair[0], (float) $pair[1]];
            }
        }
        usort($out, fn ($a, $b) => $a[0] <=> $b[0]);

        return $out;
    }

    /** The unit price of a piece of this longest side, or null over the last band (the computed price applies). */
    public function unitFor(float $size): ?float
    {
        foreach ($this->tiers() as [$upTo, $price]) {
            if ($size <= $upTo * (1 + self::TOLERANCE) + 1e-6) {
                return $price;
            }
        }

        return null;
    }

    public function isCharm(?ModelFile $file): bool
    {
        return $file !== null && $file->origin === 'tool' && $file->origin_ref === self::KIND;
    }

    /**
     * What the tool page needs to show the price before an order exists: the bands with the amount for 1..MAX_COPIES pieces
     * already in the visitor's currency, converted the way the order converts (the total of the pieces, not the piece times
     * the number), so the page's number is the order's. Null while no band is saved or the farm is not offered here.
     *
     * @return array{tolerance: float, bands: list<array{0: float, 1: list<string>}>}|null
     */
    public function forPage(): ?array
    {
        if (ProductPrice::enabled() || NextStep::mode() !== NextStep::FARM || ! ($tiers = $this->tiers())) {
            return null;
        }
        $bands = [];
        foreach ($tiers as [$upTo, $price]) {
            $row = [];
            for ($q = 1; $q <= PlateLayout::MAX_COPIES; $q++) {
                $row[] = Money::price(round($price * $q, 2))->format();
            }
            $bands[] = [$upTo, $row];
        }

        return ['tolerance' => self::TOLERANCE, 'bands' => $bands];
    }

    /** @return array{kind: string, size_mm: float, unit: float, copies: int, total: float}|null */
    public function forOrder(FarmOrder $order): ?array
    {
        if (! $this->tiers() || ! $this->isCharm($order->modelFile)) {
            return null;
        }
        $box = $order->check['piece_dims'] ?? $order->check['dims'] ?? null;
        $dims = is_array($box) ? Dimensions::fromArray($box)
            : (is_array($order->modelFile?->bbox) ? Dimensions::fromArray($order->modelFile->bbox)->scaled((float) ($order->unit_scale ?: 1) * (float) ($order->scale ?: 1)) : null);
        if (! $dims || $dims->max() <= 0) {
            return null;
        }
        $unit = $this->unitFor($dims->max());
        if ($unit === null) {
            return null;
        }
        $copies = max(1, (int) $order->copies);

        return ['kind' => self::KIND, 'size_mm' => round($dims->max(), 1), 'unit' => $unit, 'copies' => $copies, 'total' => round($unit * $copies, 2)];
    }
}
