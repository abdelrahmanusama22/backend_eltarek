<?php

namespace App\Domain\Pricing;

use App\Models\Trim;

final class PricingService
{
    public static function executivePrice(Trim $trim): Money
    {
        return new Money(max(0, (int) $trim->price_egp));
    }
}
