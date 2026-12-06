<?php

namespace App\Domain\Sales;

use App\Domain\Farm\FarmSettings;

/**
 * The salespeople's price list of municipality models (docs/W.md section 17): a price per tile by the plate's size, a discount by the
 * number of tiles, optional surcharges for a frame and a label, the VAT, the validity and the delivery time. Kept as the farm setting
 * `sales_prices` (defaults in config/farm.php: PLACEHOLDER numbers until the admin confirms them at /admin/sales/prices).
 */
final class SalesPrices
{
    public const KEY = 'sales_prices';

    /** the plates a model may be printed on (MapBuilder::CHOICES plate) */
    public const PLATES = ['180', '250', '350'];

    public function __construct(private readonly FarmSettings $settings) {}

    /**
     * The list as it applies now: the admin's values over the defaults, every key present.
     *
     * @return array{tile: array<string, float>, discounts: list<array{0: int, 1: float}>, frame: float, label: float, vat_percent: float, valid_days: int, delivery: string, vat_note: string, confirmed: bool}
     */
    public function list(): array
    {
        $defaults = (array) config('farm.settings.'.self::KEY);
        $set = (array) ($this->settings->get(self::KEY) ?? []);
        $list = array_replace($defaults, $set);
        $tile = [];
        foreach (self::PLATES as $plate) {
            $tile[$plate] = max(0.0, (float) (($list['tile'] ?? [])[$plate] ?? ($defaults['tile'][$plate] ?? 0)));
        }
        $discounts = [];
        foreach ((array) ($list['discounts'] ?? []) as $row) {
            if (is_array($row) && count($row) >= 2 && (int) $row[0] >= 1) {
                $discounts[] = [(int) $row[0], min(90.0, max(0.0, (float) $row[1]))];
            }
        }
        usort($discounts, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return [
            'tile' => $tile, 'discounts' => $discounts,
            'frame' => max(0.0, (float) ($list['frame'] ?? 0)), 'label' => max(0.0, (float) ($list['label'] ?? 0)),
            'vat_percent' => max(0.0, (float) ($list['vat_percent'] ?? 21)), 'valid_days' => max(1, (int) ($list['valid_days'] ?? 30)),
            'delivery' => (string) ($list['delivery'] ?? ''), 'vat_note' => (string) ($list['vat_note'] ?? ''),
            'confirmed' => (bool) ($list['confirmed'] ?? false),
        ];
    }

    /** Whether offers may go out: the admin has confirmed the numbers (the shipped ones are placeholders). */
    public function confirmed(): bool
    {
        return $this->list()['confirmed'];
    }

    /** The discount in percent for this many tiles: the row with the most tiles that the count reaches. */
    public static function discountFor(int $tiles, array $discounts): float
    {
        $pct = 0.0;
        foreach ($discounts as [$from, $percent]) {
            if ($tiles >= (int) $from) {
                $pct = (float) $percent;
            }
        }

        return $pct;
    }

    /**
     * The price of a model: tiles × the tile's price, less the discount for their number, plus the surcharges; whole crowns without
     * VAT, the VAT on top. What an offer stores as the price it was sent with.
     *
     * @return array{plate: int, tiles: int, unit: float, tiles_total: float, discount_percent: float, discount: float, frame: float, label: float, net: float, vat_percent: float, vat: float, gross: float, currency: string, valid_days: int, delivery: string, vat_note: string, confirmed: bool}
     */
    public function quote(int $plate, int $tiles, bool $frame = false, bool $label = false): array
    {
        $list = $this->list();
        $plate = in_array((string) $plate, self::PLATES, true) ? $plate : (int) self::PLATES[0];
        $tiles = max(1, $tiles);
        $unit = (float) $list['tile'][(string) $plate];
        $tilesTotal = round($unit * $tiles);
        $pct = self::discountFor($tiles, $list['discounts']);
        $discount = round($tilesTotal * $pct / 100);
        $frameCzk = $frame ? round($list['frame']) : 0.0;
        $labelCzk = $label ? round($list['label']) : 0.0;
        $net = $tilesTotal - $discount + $frameCzk + $labelCzk;
        $vat = round($net * $list['vat_percent'] / 100, 2);

        return [
            'plate' => $plate, 'tiles' => $tiles, 'unit' => $unit, 'tiles_total' => $tilesTotal, 'discount_percent' => $pct, 'discount' => $discount,
            'frame' => $frameCzk, 'label' => $labelCzk, 'net' => $net, 'vat_percent' => $list['vat_percent'], 'vat' => $vat, 'gross' => round($net + $vat, 2),
            'currency' => 'CZK', 'valid_days' => $list['valid_days'], 'delivery' => $list['delivery'], 'vat_note' => $list['vat_note'], 'confirmed' => $list['confirmed'],
        ];
    }
}
