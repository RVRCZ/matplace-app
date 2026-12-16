<?php

namespace App\Support;

use App\Domain\Farm\ProductPrice;
use App\Domain\Farm\StatuePrice;
use App\Domain\Tools\ToolVisibility;
use Illuminate\Support\Collection;

/** Historical dimensions and times, but the same live statue prices as the size slider. */
final class PrintExamples
{
    public static function visible(): Collection
    {
        $tiers = app(StatuePrice::class)->tiers();

        return collect(config('site.example_items', []))
            ->filter(fn ($row) => ToolVisibility::isPublic($row['tool']))
            ->map(function ($row) use ($tiers) {
                if ($row['tool'] === 'figure') {
                    $row['price'] = [];
                    if (ProductPrice::enabled()) {
                        $row['price'][Money::CZK] = ProductPrice::total($row['grams']);
                    } else {
                        foreach ($tiers as [$limit, $price]) {
                            if ($row['mm'] <= $limit) {
                                $row['price'][Money::CZK] = $price;
                                break;
                            }
                        }
                    }
                }
                // Sample uploads expire. Their tools remain available in each language.
                $row['url'] = ToolSeo::url($row['tool']).($row['tool'] === 'figure' ? '?height='.$row['mm'] : '');

                return $row;
            });
    }

    public static function priced(string $currency): Collection
    {
        return self::visible()->filter(fn ($row) => isset($row['price'][$currency]))
            ->sortByDesc(fn ($row) => $row['tool'] === 'figure' && $row['mm'] === 120)
            ->unique('tool');
    }
}
