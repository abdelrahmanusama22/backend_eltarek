<?php

namespace Tests\Unit;

use App\Domain\Pricing\PricingService;
use App\Models\Trim;
use PHPUnit\Framework\TestCase;

class PricingServiceTest extends TestCase
{
    public function test_official_price_is_returned_without_markup_and_never_negative(): void
    {
        $withMarkup = new Trim(['price_egp' => 1_000_000, 'markup_percentage' => 5]);
        $withNegativeMarkup = new Trim(['price_egp' => 1_000_000, 'markup_percentage' => -4.5]);
        $negativePrice = new Trim(['price_egp' => -500, 'markup_percentage' => 5]);

        $this->assertSame(1_000_000, PricingService::executivePrice($withMarkup)->egp);
        $this->assertSame(1_000_000, PricingService::executivePrice($withNegativeMarkup)->egp);
        $this->assertSame(0, PricingService::executivePrice($negativePrice)->egp);
    }
}
