<?php

namespace Tests\Unit;

use App\Services\CatalogMatchPreview;
use PHPUnit\Framework\TestCase;

class CatalogMatchPreviewTest extends TestCase
{
    public function test_it_counts_unique_matches_and_flags_uncertain_quotes(): void
    {
        $products = array_map(fn ($volume) => [
            'network' => 'mtn', 'volume_mb' => $volume, 'selling_price_pesewas' => 1000,
        ], [1000, 2000, 3000, 4000, 5000]);
        $bundle = fn ($volume, $price, $id = 'aaaaaaaaaaaaaaaaaaaaaaaa') => [
            'network' => 'mtn', 'type' => 'cheap', 'volume_mb' => $volume * 1024,
            'price' => $price, 'id' => $id, 'currency' => 'GHS',
        ];
        $counts = (new CatalogMatchPreview())->summarize($products, [
            $bundle(1, '5.00'), $bundle(2, '5.00'), $bundle(2, '5.00'),
            $bundle(3, '5.00', 'invalid'), $bundle(4, '10.00'),
        ], 'cheap');
        $this->assertSame(['matched' => 1, 'missing' => 1, 'ambiguous' => 1, 'invalid_quote' => 1, 'margin_review' => 1], $counts);
    }
}
