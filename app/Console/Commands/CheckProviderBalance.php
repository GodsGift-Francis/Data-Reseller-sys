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
 * so a monitoring blip does not become a false alarm at 3am.
 */
class CheckProviderBalance extends Command
{
    protected $signature = 'provider:balance';

    protected $description = 'Alert if the upstream data float is running low.';

    public function handle(ProviderBalanceService $balances, SettingsService $settings, SmsService $sms): int
    {
        $balance = $balances->balancePesewas();

        if ($balance === null) {
            $this->warn('Balance not configured or unreadable. No alert sent.');

            return self::SUCCESS;
        }

        $formatted = 'GHS ' . number_format($balance / 100, 2);
        $this->line('Upstream float: ' . $formatted);

        if ($balance >= $balances->thresholdPesewas()) {
            $this->info('Above threshold. Nothing to do.');

            return self::SUCCESS;
        }

        Log::critical('Upstream data float is low', ['balance_pesewas' => $balance]);

        $alertPhone = $settings->get('alerts.phone');

        if ($alertPhone) {
            $sms->send($alertPhone, "Datari: upstream data float is low at {$formatted}. Top up before deliveries start failing.");
        }

        $this->error('LOW. Alert sent.');

        return self::SUCCESS;
    }
}
