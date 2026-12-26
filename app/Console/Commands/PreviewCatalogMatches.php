<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\CatalogMatchPreview;
use App\Services\Providers\DataSiteBuilderApiClient;
use Illuminate\Console\Command;
use Throwable;

class PreviewCatalogMatches extends Command
{
    protected $signature = 'catalog:preview-matches {--type=cheap : Supplier bundle type, cheap or instant}';
    protected $description = 'Summarize supplier catalogue matches without changing products or submitting orders.';

    public function handle(DataSiteBuilderApiClient $supplier, CatalogMatchPreview $preview): int
    {
        $type = (string) $this->option('type');
        if (! in_array($type, ['cheap', 'instant'], true) || ! $supplier->hasApiKey()) {
            $this->error('Choose cheap or instant and configure the supplier key first.');
            return self::FAILURE;
        }
        try {
            $response = $supplier->catalog(null, $type);
        } catch (Throwable) {
            $this->error('Supplier catalogue unavailable. No products were changed.');
            return self::FAILURE;
        }
        $bundles = $response['body']['data']['bundles'] ?? null;
        if ($response['http_status'] < 200 || $response['http_status'] >= 300
            || ($response['body']['status'] ?? null) !== 'success' || ! is_array($bundles)) {
            $this->error('Supplier catalogue could not be read. No products were changed.');
            return self::FAILURE;
        }
        $products = Product::active()->with('network')->get()->map(fn ($product) => [
            'network' => $product->network?->code,
            'volume_mb' => $product->volume_mb,
            'selling_price_pesewas' => $product->selling_price_pesewas,
        ]);
        $counts = $preview->summarize($products, $bundles, $type);
        foreach ($counts as $label => $count) {
            $this->line($label.': '.$count);
        }
        $this->comment('Preview only. Margin assumes a 1.95% payment fee. No products were changed or orders submitted.');
        return self::SUCCESS;
    }
}
