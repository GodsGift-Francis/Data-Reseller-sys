<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Network;
use Illuminate\Database\Seeder;

class NetworkSeeder extends Seeder
{
    /**
     * Prefixes are the live Ghana NCA allocations. They are what lets the system
     * take a recipient number and know, without asking, which network to load.
     */
    public function run(): void
    {
        $networks = [
            [
                'code' => 'mtn',
                'name' => 'MTN',
                'brand_color' => '#FFCB05',
                'msisdn_prefixes' => ['24', '54', '55', '59', '25', '53'],
                'sort_order' => 1,
            ],
            [
                'code' => 'telecel',
                'name' => 'Telecel',
                'brand_color' => '#E60000',
                'msisdn_prefixes' => ['20', '50'],
                'sort_order' => 2,
            ],
            [
                'code' => 'airteltigo',
                'name' => 'AirtelTigo',
                'brand_color' => '#0A2896',
                'msisdn_prefixes' => ['26', '56', '27', '57'],
                'sort_order' => 3,
            ],
        ];

        foreach ($networks as $network) {
            Network::updateOrCreate(['code' => $network['code']], $network);
        }
    }
}
