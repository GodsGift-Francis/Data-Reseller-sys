<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Network;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class InitializeCatalog extends Command
{
    protected $signature = 'catalog:initialize {--preview : Show counts without writing}';

    protected $description = 'Add missing catalog entries without changing existing products or supplier data.';

    public function handle(): int
    {
        $path = database_path('data/prices.json');
        if (! is_file($path)) {
            $this->error('Catalog price file is missing.');
            return self::FAILURE;
        }

        $catalog = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $networks = [
            'mtn' => ['name' => 'MTN', 'brand_color' => '#FFCB05', 'msisdn_prefixes' => ['24', '54', '55', '59', '25', '53'], 'sort_order' => 1],
            'telecel' => ['name' => 'Telecel', 'brand_color' => '#E60000', 'msisdn_prefixes' => ['20', '50'], 'sort_order' => 2],
            'airteltigo' => ['name' => 'AirtelTigo', 'brand_color' => '#0A2896', 'msisdn_prefixes' => ['26', '56', '27', '57'], 'sort_order' => 3],
        ];

        $count = 0;
        $preview = (bool) $this->option('preview');
        DB::transaction(function () use ($catalog, $networks, $preview, &$count): void {
            foreach ($networks as $code => $attributes) {
                $network = Network::where('code', $code)->first();
                if (! $network && ! $preview) {
                    $network = Network::create(['code' => $code] + $attributes);
                }
                foreach ($catalog[$code] ?? [] as $bundle) {
                    $volume = (int) ($bundle['volume_mb'] ?? 0);
                    $validity = (int) ($bundle['validity_days'] ?? 30);
                    $price = (int) round((float) ($bundle['selling_cedis'] ?? 0) * 100);
                    if ($volume <= 0 || $price <= 0) {
                        continue;
                    }
                    $label = $volume < 1000 ? $volume.'MB' : rtrim(rtrim(number_format($volume / 1000, 1, '.', ''), '0'), '.').'GB';
                    $sku = strtoupper($code).'-'.$label.'-'.($validity === 0 ? 'NX' : $validity.'D');
                    if (Product::withTrashed()->where('sku', $sku)->exists()) {
                        continue;
                    }
                    $count++;
                    if (! $preview) {
                        Product::create([
                            'network_id' => $network->id, 'sku' => $sku,
                            'name' => $attributes['name'].' '.$label.' Data',
                            'volume_mb' => $volume, 'validity_days' => $validity,
                            'selling_price_pesewas' => $price, 'base_price_pesewas' => 0,
                            'provider_code' => null, 'is_active' => (bool) ($bundle['is_active'] ?? true),
                        ]);
                    }
                }
            }
        });
        $this->info(($preview ? 'Missing bundles: ' : 'Added bundles: ').$count);
        return self::SUCCESS;
    }
}
