<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RetryRefundJob;
use App\Models\Order;
use App\Services\RefundService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * F1 sweep: every paid order whose delivery failed and whose refund has not
 * landed gets retried, with backoff between attempts. Scheduled every five
 * minutes; safe to run by hand any time (idempotent).
 *
 * Exit code is non-zero while any refund is still outstanding after this run,
 * so a cron wrapper can page the owner instead of the failure living only in
 * a log line.
 */
class RetryRefunds extends Command
{
    protected $signature = 'refunds:retry';

    protected $description = 'Retry failed auto-refunds with backoff until the money is back.';

    public function handle(RefundService $refunds): int
    {
        $outstanding = RefundService::retryableQuery()
            ->with(['customer', 'product'])
            ->orderBy('paid_at')
            ->limit(100)
            ->get();

        if ($outstanding->isEmpty()) {
            $this->info('No outstanding refunds.');

            return self::SUCCESS;
        }

        $due = $outstanding->filter(fn (Order $order): bool => $refunds->isDueForRetry($order));

        foreach ($due as $order) {
            RetryRefundJob::dispatchSync($order->id);
        }

        $remaining = RefundService::retryableQuery()->count();

        $this->line("Outstanding refunds: {$outstanding->count()} (due this run: {$due->count()}, remaining: {$remaining})");

        if ($remaining > 0) {
            Log::critical('Refunds still outstanding after retry sweep', [
                'remaining' => $remaining,
                'references' => RefundService::retryableQuery()->pluck('reference')->all(),
            ]);

            return self::FAILURE;
        }

        $this->info('All outstanding refunds have landed.');

        return self::SUCCESS;
    }
}
