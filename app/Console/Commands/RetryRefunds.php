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
 * landed gets retried, with backoff between attempts. It first polls
 * Paystack for refunds still pending at the processor (webhook fallback —
 * a refund that later fails re-enters this sweep instead of stranding the
 * customer). Scheduled every five minutes; safe to run by hand (idempotent).
 *
 * Exit code is non-zero while a retryable refund is still outstanding, or a
 * pending refund is stale (refunds.pending_alert_hours, default 72), so a
 * cron wrapper can page the owner instead of the failure living in a log.
 */
class RetryRefunds extends Command
{
    protected $signature = 'refunds:retry';

    protected $description = 'Retry failed auto-refunds with backoff until the money is back.';

    public function handle(RefundService $refunds): int
    {
        $polled = $refunds->pollPendingRefunds();

        if ($polled > 0) {
            $this->line("Polled Paystack for {$polled} pending refund(s).");
        }

        $outstanding = RefundService::retryableQuery()
            ->with(['customer', 'product'])
            ->orderBy('paid_at')
            ->limit(100)
            ->get();

        if ($outstanding->isEmpty()) {
            $pending = RefundService::pendingQuery()->count();
            $stale = $refunds->stalePendingCount();

            if ($pending > 0) {
                $this->line("Refunds pending at Paystack: {$pending} (stale: {$stale}).");
            }

            if ($stale > 0) {
                Log::critical('Paystack refunds pending beyond alert threshold', ['stale' => $stale]);

                return self::FAILURE;
            }

            $this->info('No outstanding refunds.');

            return self::SUCCESS;
        }

        $due = $outstanding->filter(fn (Order $order): bool => $refunds->isDueForRetry($order));

        foreach ($due as $order) {
            RetryRefundJob::dispatchSync($order->id);
        }

        $remaining = RefundService::retryableQuery()->count();

        $pending = RefundService::pendingQuery()->count();
        $stale = $refunds->stalePendingCount();
        $this->line("Outstanding refunds: {$outstanding->count()} (due this run: {$due->count()}, remaining: {$remaining}, pending at Paystack: {$pending}, stale pending: {$stale})");

        if ($remaining > 0 || $stale > 0) {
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
