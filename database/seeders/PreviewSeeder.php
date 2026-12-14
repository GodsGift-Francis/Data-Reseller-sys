<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Models\Order;
use App\Services\SettingsService;
use Illuminate\Database\Seeder;

class PreviewSeeder extends Seeder
{
    public function run(): void
    {
        if (User::exists() || Order::exists()) {
            throw new \RuntimeException('Preview setup requires a fresh database. Existing accounts or orders were found.');
        }
        $this->call([RoleSeeder::class, NetworkSeeder::class, ProductSeeder::class]);
        $settings = app(SettingsService::class);
        $settings->set('orders.enabled', false, 'orders');
        $settings->set('delivery.driver', 'mock', 'delivery');
        $settings->set('business.name', 'Datari');
        $settings->set('business.whatsapp', '');
        $settings->set('business.ussd', '');
        $settings->set('whatsapp.enabled', false, 'whatsapp');
    }
}
