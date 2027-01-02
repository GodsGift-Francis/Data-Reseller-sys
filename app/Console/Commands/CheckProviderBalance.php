<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ProviderBalanceService;
use App\Services\SettingsService;
use App\Services\SmsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Sprint 5. Runs on a schedule. If the upstream float is below the threshold, it
 * logs loudly and texts the alert number so the owner can top up before deliveries
 * start failing. It only alerts on a real reading, never on an unreachable endpoint,
 * so a monitoring blip does not become a false alarm at 3am. The failover
 * provider is checked too once its balance endpoint is configured, and each
 * alert names the provider that is low.
 */
class CheckProviderBalance extends Command
{
    protected $signature = 'provider:balance';

    protected $description = 'Alert if the upstream data float is running low.';

    public function handle(ProviderBalanceService $balances, SettingsService $settings, SmsService $sms): int
    {
        /* The secondary float only matters once a failover balance endpoint is
           configured; without one there is nothing to read and no alert. */
        $providers = ['delivery' => 'Primary provider'];

        if (filled($settings->get('delivery.secondary.balance_endpoint'))) {
            $providers['delivery.secondary'] = 'Secondary provider';
        }

        foreach ($providers as $prefix => $fallbackName) {
            $name = filled($settings->get("{$prefix}.provider_name"))
                ? (string) $settings->get("{$prefix}.provider_name")
                : $fallbackName;

            $balance = $balances->balancePesewas($prefix);

            if ($balance === null) {
                $this->warn("Balance not configured or unreadable ({$name}). No alert sent.");

                continue;
            }

            $formatted = 'GHS '.number_format($balance / 100, 2);
            $this->line("Upstream float ({$name}): ".$formatted);

            if ($balance >= $balances->thresholdPesewas($prefix)) {
                $this->info("Above threshold ({$name}). Nothing to do.");

                continue;
            }

            Log::critical('Upstream data float is low', [
                'provider' => $name,
                'prefix' => $prefix,
                'balance_pesewas' => $balance,
            ]);

            $alertPhone = $settings->get('alerts.phone');

            if ($alertPhone) {
                $sms->send($alertPhone, "Datari: upstream data float is low at {$formatted} for {$name}. Top up before deliveries start failing.");
            }

            $this->error("LOW ({$name}). Alert sent.");
        }

        return self::SUCCESS;
    }
}
