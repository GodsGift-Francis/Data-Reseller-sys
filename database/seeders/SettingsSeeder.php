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
            ['group' => 'refunds', 'key' => 'refunds.retry_alert_after_attempts', 'value' => 5],
            ['group' => 'refunds', 'key' => 'refunds.delay_sms_after_attempts', 'value' => 3],
            ['group' => 'refunds', 'key' => 'refunds.pending_alert_hours', 'value' => 72],
            ['group' => 'ussd', 'key' => 'ussd.enabled', 'value' => true],
            ['group' => 'ussd', 'key' => 'ussd.gateway', 'value' => 'auto'],
            ['group' => 'ussd', 'key' => 'ussd.payment_mode', 'value' => 'sms_link'],
        ];

        foreach ($settings as $setting) {
            Setting::updateOrCreate(['key' => $setting['key']], $setting);
        }

        /* Async delivery defaults for the primary and the failover provider.
           firstOrCreate, not updateOrCreate: reseeding must never wipe a
           configured endpoint or field mapping. Secrets are never seeded. */
        $providerDefaults = [
            'provider_name' => null,
            'endpoint' => null,
            'auth_type' => 'bearer',
            'auth_header' => 'X-API-Key',
            'field_msisdn' => 'recipient',
            'field_bundle' => 'plan',
            'field_network' => null,
            'network_map' => null,
            'send_amount' => true,
            'field_amount' => 'amount',
            'amount_source' => 'selling',
            'amount_unit' => 'pesewas',
            'field_reference' => 'reference',
            'number_format' => 'local',
            'success_path' => 'status',
            'success_value' => 'success',
            'status_path' => 'status',
            'delivered_values' => 'delivered,completed,complete,success,successful,sent,done',
            'processing_values' => 'processing,pending,accepted,queued,in_progress,inprogress',
            'failed_values' => 'failed,failure,refunded,rejected,error,declined,cancelled,canceled',
            'reference_path' => 'reference',
            'status_endpoint' => null,
            'status_reference_param' => 'reference',
            'webhook_signature_header' => 'X-Signature',
            'webhook_reference_path' => 'reference',
            'webhook_provider_reference_path' => 'data.reference',
            'balance_endpoint' => null,
            'balance_path' => 'balance',
            'balance_unit' => 'cedis',
            'balance_threshold_pesewas' => 5000_00,
        ];

        foreach (['delivery', 'delivery.secondary'] as $prefix) {
            foreach ($providerDefaults as $suffix => $value) {
                Setting::firstOrCreate(
                    ['key' => "{$prefix}.{$suffix}"],
                    ['group' => 'delivery', 'value' => $value],
                );
            }
        }

        foreach ([
            'delivery.poll_initial_seconds' => 30,
            'delivery.poll_max_seconds' => 300,
            'delivery.poll_timeout_minutes' => 90,
        ] as $key => $value) {
            Setting::firstOrCreate(
                ['key' => $key],
                ['group' => 'delivery', 'value' => $value],
            );
        }
    }
}
