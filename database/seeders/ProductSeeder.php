<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Network;
use App\Models\Product;
use Illuminate\Database\Seeder;

/**
 * Prices live in database/data/prices.json, not in this file. A price list is
 * data that changes when suppliers change it, and it should not require a code
 * edit and a deploy. Re-running the seeder updates prices in place by SKU.
 */
class ProductSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('data/prices.json');

        if (! file_exists($path)) {
            $this->command->error('database/data/prices.json is missing.');

            return;
        }

        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $seeded = 0;
        $skipped = 0;

        foreach ($data as $networkCode => $bundles) {
            if (str_starts_with((string) $networkCode, '_') || ! is_array($bundles)) {
                continue;   /* metadata keys such as _note */
            }

            $network = Network::where('code', $networkCode)->first();

            if (! $network) {
                $this->command->warn("Unknown network '{$networkCode}', skipped.");
                continue;
            }

            foreach ($bundles as $bundle) {
                /* A zero selling price is an unfilled placeholder, not a free bundle. */
                if ((float) $bundle['selling_cedis'] <= 0) {
                    $skipped++;
                    continue;
                }

                $volumeMb = (int) $bundle['volume_mb'];
                $validity = (int) ($bundle['validity_days'] ?? 30);
                $label = $volumeMb < 1000
                    ? $volumeMb . 'MB'
                    : rtrim(rtrim(number_format($volumeMb / 1000, 1), '0'), '.') . 'GB';

                $sku = strtoupper($network->code) . '-' . $label . '-' . ($validity === 0 ? 'NX' : $validity . 'D');

                Product::updateOrCreate(
                    ['sku' => $sku],
                    [
                        'network_id' => $network->id,
                        'name' => $network->name . ' ' . $label . ' Data',
                        'provider_code' => $bundle['provider_code'] ?? null,
                        'volume_mb' => $volumeMb,
                        'validity_days' => $validity,
                        'base_price_pesewas' => (int) round(((float) ($bundle['base_cedis'] ?? 0)) * 100),
                        'selling_price_pesewas' => (int) round(((float) $bundle['selling_cedis']) * 100),
                        'is_active' => (bool) ($bundle['is_active'] ?? true),
                    ],
                );

                $seeded++;
            }
        }

        $this->command->info("Seeded {$seeded} bundles. Skipped {$skipped} placeholder rows with no selling price.");
    }
}
