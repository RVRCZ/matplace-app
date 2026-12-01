<?php

namespace App\Domain\Farm;

use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Support\Money;

/**
 * A price paid before the slice (docs/AN.md §27): the real one (priceFor over the sliced numbers, the same delivery and
 * currency) is kept next to it for the farm's own measure (`sliced_total`, `sliced_print_total`); the customer's stays.
 * When the print alone came out dearer than promised by more than farm.quote.hold_percent and farm.quote.hold_czk both,
 * the order is held for the operator (`hold`). The print price before any discount is compared, so a code used up by
 * this very payment does not count as a dearer slice.
 */
final class PriceHold
{
    public function __construct(private readonly OrderService $orders) {}

    /** Fills the order's price; the caller saves it. True = held for the operator. */
    public function judge(FarmOrder $order, FarmPrinter $printer): bool
    {
        $paid = (array) $order->price;
        $sliced = $this->orders->priceFor($order, $printer, $order->delivery, null, $order->shipping_address['country'] ?? null, (string) $order->currency);
        $real = (float) ($sliced['print_before_discount'] ?? $sliced['print_total']);
        $quoted = (float) ($paid['print_before_discount'] ?? $paid['print_total'] ?? 0);
        $czk = (float) config('farm.quote.hold_czk', 50);
        $over = ($order->currency ?: Money::CZK) === Money::CZK ? $czk : $czk / max(0.0001, Money::rate());
        $hold = $quoted > 0 && $real > $quoted * (1 + (float) config('farm.quote.hold_percent', 30) / 100) && $real - $quoted > $over;
        $order->price = array_merge($paid, ['sliced_total' => $sliced['total'], 'sliced_print_total' => $sliced['print_total']],
            $hold ? ['hold' => ['sliced' => $real, 'quoted' => $quoted]] : []);
        $order->events()->create(['from' => $order->status, 'to' => $order->status, 'actor' => 'system',
            'note' => 'sliced at '.$real.' against '.$quoted.' paid'.($hold ? ': held for the operator' : '')]);

        return $hold;
    }
}
