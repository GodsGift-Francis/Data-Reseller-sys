<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Providers\KorbaApiClient;

/** Compare retail products with a supplier catalogue without changing either. */
class CatalogMatchPreview
{
    public function summarize(iterable $products, array $bundles, string $type): array
    {
        $counts = ['matched' => 0, 'missing' => 0, 'ambiguous' => 0, 'invalid_quote' => 0, 'margin_review' => 0];
        foreach ($products as $product) {
            $matches = array_values(array_filter($bundles, static function ($bundle) use ($product, $type): bool {
                if (! is_array($bundle) || ($bundle['network'] ?? null) !== $product['network']
                    || ($bundle['type'] ?? null) !== $type) {
                    return false;
                }
                $volume = (float) ($bundle['volume_mb'] ?? 0);
                return $volume > 0 && abs($volume / 1024 - $product['volume_mb'] / 1000) <= 0.05;
            }));
            if (count($matches) !== 1) {
                $counts[count($matches) === 0 ? 'missing' : 'ambiguous']++;
                continue;
            }
            $bundle = $matches[0];
            $cost = KorbaApiClient::amountPesewas($bundle['price'] ?? null);
            if (! preg_match('/^[a-f0-9]{24}$/i', (string) ($bundle['id'] ?? ''))
                || ($bundle['currency'] ?? 'GHS') !== 'GHS' || $cost === false || $cost <= 0) {
                $counts['invalid_quote']++;
            } elseif (intdiv((int) $product['selling_price_pesewas'] * 9805, 10000) <= $cost) {
                $counts['margin_review']++;
            } else {
                $counts['matched']++;
            }
        }
        return $counts;
    }
}
