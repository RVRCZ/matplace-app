<?php

namespace Tests\Unit;

use App\Domain\Farm\ProductPrice;
use PHPUnit\Framework\TestCase;

class ProductPriceTest extends TestCase
{
    public function test_progressive_prices_and_continuity(): void
    {
        foreach ([[0.1, 49], [10, 100], [25, 235], [49.8, 433], [50, 435], [100, 785], [150, 1085], [250, 1585], [251, 1589]] as [$grams, $price]) {
            $this->assertSame($price, ProductPrice::total($grams));
        }
        for ($i = 1; $i <= 3000; $i++) {
            $delta = ProductPrice::total($i / 10) - ProductPrice::total(($i - 1) / 10);
            $this->assertContains($delta, [0, 1]);
        }
    }
}
