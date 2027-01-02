<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            ['group' => 'business', 'key' => 'business.name', 'value' => 'Datari'],
            ['group' => 'business', 'key' => 'business.ussd', 'value' => '*415*13*1226#'],
            ['group' => 'business', 'key' => 'business.whatsapp', 'value' => '+233537054673'],
            ['group' => 'business', 'key' => 'business.currency', 'value' => 'GHS'],
            ['group' => 'whatsapp', 'key' => 'whatsapp.enabled', 'value' => false],
            ['group' => 'ai', 'key' => 'ai.provider', 'value' => 'anthropic'],
            ['group' => 'social', 'key' => 'social.n8n_webhook', 'value' => null],
            ['group' => 'delivery', 'key' => 'delivery.driver', 'value' => 'mock'],
            ['group' => 'delivery', 'key' => 'delivery.number_format', 'value' => 'local'],
            ['group' => 'delivery', 'key' => 'delivery.amount_unit', 'value' => 'pesewas'],
            ['group' => 'sms', 'key' => 'sms.sender_id', 'value' => 'Datari'],
            ['group' => 'orders', 'key' => 'orders.enabled', 'value' => true],
            ['group' => 'orders', 'key' => 'orders.daily_cap', 'value' => 0],
            ['group' => 'delivery', 'key' => 'delivery.mock_outcome', 'value' => 'success'],
            ['group' => 'alerts', 'key' => 'alerts.phone', 'value' => null],
            ['group' => 'ussd', 'key' => 'ussd.enabled', 'value' => true],
            ['group' => 'ussd', 'key' => 'ussd.gateway', 'value' => 'auto'],
            ['group' => 'ussd', 'key' => 'ussd.payment_mode', 'value' => 'sms_link'],
        ];

        foreach ($settings as $setting) {
            Setting::updateOrCreate(['key' => $setting['key']], $setting);
        }
    }
}
