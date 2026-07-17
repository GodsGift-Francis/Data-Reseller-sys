<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Support\Money;

/**
 * The single authority on what a customer is charged and what the business keeps.
 *
 * The business rule from the brief is absolute: base prices and profit never
 * appear on a customer surface. This service is the only place both numbers are
 * touched together, which means there is exactly one file to audit for a leak.
 */
class PricingService
{
    public function sellingPrice(Product $product): Money
    {
        return Money::fromPesewas($product->selling_price_pesewas);
    }

    /** Admin reporting only. Never call this from a customer-facing surface. */
    public function margin(Product $product): Money
    {
        return Money::fromPesewas($product->selling_price_pesewas - $product->base_price_pesewas);
    }

    /** Admin reporting only. */
    public function marginPercent(Product $product): float
    {
        if ($product->selling_price_pesewas === 0) {
            return 0.0;
        }

        return round(
            ($product->selling_price_pesewas - $product->base_price_pesewas)
            / $product->selling_price_pesewas * 100,
            2,
        );
    }

    /**
     * A selling price below cost is almost always a data-entry slip, not a
     * deliberate loss leader. Surface it rather than silently sell at a loss.
     */
    public function isUnderpriced(Product $product): bool
    {
        return $product->selling_price_pesewas < $product->base_price_pesewas;
    }
}
