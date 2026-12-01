<?php

namespace App\Domain\Farm;

/**
 * The packing of a giant statue's parts (docs/AW.md): by weight into boxes, a box costing a fixed amount. Called by the
 * price (OrderService::priceFor) and by the farm side that ships the parts. Amounts in CZK without VAT.
 */
final class GiantPacking
{
    /** How many boxes the parts weigh into (at least one). */
    public static function boxes(float $grams): int
    {
        $box = max(1.0, (float) config('farm.giant.box_kg', 10) * 1000);

        return max(1, (int) ceil($grams / $box));
    }

    /** May the parts go as parcels (up to `parcel_max_kg` in all), or only on a pallet / picked up? */
    public static function parcelAllowed(float $grams): bool
    {
        return $grams <= (float) config('farm.giant.parcel_max_kg', 15) * 1000;
    }

    /** The packing's price: boxes × the price of one. */
    public static function price(float $grams): float
    {
        return self::boxes($grams) * (float) config('farm.giant.box_price_czk', 60);
    }
}
