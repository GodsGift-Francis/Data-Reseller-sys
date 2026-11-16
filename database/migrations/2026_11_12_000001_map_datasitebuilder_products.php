<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        $path = database_path('data/prices.json');
        if (! is_file($path)) {
            throw new \RuntimeException('Supplier price map database/data/prices.json is missing.');
        }

        $catalog = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        foreach ($catalog as $network => $bundles) {
            if (str_starts_with((string) $network, '_') || ! is_array($bundles)) {
                continue;
            }

            foreach ($bundles as $bundle) {
                $volume = (int) ($bundle['volume_mb'] ?? 0);
                $validity = (int) ($bundle['validity_days'] ?? 30);
                $label = $volume < 1000
                    ? $volume.'MB'
                    : rtrim(rtrim(number_format($volume / 1000, 1), '0'), '.').'GB';
                $sku = strtoupper((string) $network).'-'.$label.'-'.($validity === 0 ? 'NX' : $validity.'D');

                DB::table('products')->where('sku', $sku)->update([
                    'provider_code' => $bundle['provider_code'] ?? null,
                    'base_price_pesewas' => (int) round(((float) ($bundle['base_cedis'] ?? 0)) * 100),
                    'is_active' => (bool) ($bundle['is_active'] ?? true),
                ]);
            }
        }
    }

    public function down(): void
    {
        /* Provider IDs and wholesale costs are supplier data; no safe prior value can be reconstructed. */
    }
};
