<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Order;
use App\Services\RefundService;
use App\Services\SettingsService;
use App\Services\SmsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * F1: keeps trying a refund that Paystack could not take the first time.
 *
 * Dispatched (delayed) when the immediate refund fails, and re-dispatched by
 * the scheduled refunds:retry sweep if a job is ever lost. Idempotent: a
 * refunded order is a no-op, and RefundService itself refuses to refund twice.
 *
 * Escalation, because silent retries are how a customer ends up out of pocket
 * for a week:
 *   - after N failed attempts (default 5) the owner is texted + CRITICAL log,
 *     re-alerted at most daily;
 *   - after M attempts (default 3) the customer is texted once that their
 *     refund is being sorted (F6), instead of hearing nothing.
 */
class RetryRefundJob implements ShouldQueue
{
    use Queueable;

    /* Manual rescheduling with growing delay; one try per run. */
    public int $tries = 1;

    public function __construct(public readonly int $orderId)
    {
        $this->onQueue('delivery');
    }

    public function handle(RefundService $refunds, SettingsService $settings, SmsService $sms): void
    {
        $order = Order::with(['customer', 'product'])->find($this->orderId);

        if (! $order || $order->refunded_at !== null) {
            return;
        }

        if (! RefundService::retryableQuery()->whereKey($order->getKey())->exists()) {
            return;   /* Not ours to refund (unpaid/test/delivered). */
        }

        try {
            $refunds->refund($order, $order->refund_reason ?: $order->failure_reason ?: 'Delivery failed.');
        } catch (Throwable $e) {
            $order->refresh()->loadMissing(['customer', 'product']);

            Log::error('Refund retry failed; will try again', [
                'order' => $order->reference,
                'attempt' => $order->refund_attempts,
                'error' => $e->getMessage(),
            ]);

            $this->escalate($order, $settings, $sms);

            /* The sync driver ignores delays, so rescheduling there would
               recurse immediately forever. The scheduled sweep is the
               backstop in that configuration. */
            if (config('queue.default') !== 'sync') {
                self::dispatch($order->id)
                    ->delay(now()->addMinutes(RefundService::retryDelayMinutes((int) $order->refund_attempts)));
            }

            return;
        }

        Log::info('Refund retry succeeded', [
            'order' => $order->reference,
            'attempts' => $order->fresh()?->refund_attempts,
        ]);
    }

    private function escalate(Order $order, SettingsService $settings, SmsService $sms): void
    {
        $attempts = (int) $order->refund_attempts;
        $alertAfter = max(1, (int) $settings->get('refunds.retry_alert_after_attempts', 5));
        $notifyAfter = max(1, (int) $settings->get('refunds.delay_sms_after_attempts', 3));

        if ($attempts >= $notifyAfter && $order->refund_delay_notified_at === null) {
            $claimed = Order::whereKey($order->getKey())
                ->whereNull('refund_delay_notified_at')
                ->update(['refund_delay_notified_at' => now()]);

            if ($claimed > 0) {
                $sms->send(
                    $order->customer->msisdn,
                    "Datari: sorry, your {$order->product->volume_label} could not be delivered and your refund of GHS "
                    .number_format($order->selling_price_pesewas / 100, 2)
                    ." is taking longer than usual. We are sorting it and will text you when it lands. Ref {$order->reference}.",
                );
            }
        }

        $alertDue = $order->refund_alerted_at === null
            || $order->refund_alerted_at->lt(now()->subDay());

        if ($attempts >= $alertAfter && $alertDue) {
            Order::whereKey($order->getKey())->update(['refund_alerted_at' => now()]);

            Log::critical('AUTO-REFUND STILL FAILING after repeated attempts. Customer is out of pocket.', [
                'order' => $order->reference,
                'attempts' => $attempts,
                'amount_pesewas' => $order->selling_price_pesewas,
                'customer' => $order->customer->msisdn,
            ]);

            $alertPhone = $settings->get('alerts.phone');

            if ($alertPhone) {
                $sms->send(
                    $alertPhone,
                    "Datari ALERT: refund for {$order->reference} (GHS "
                    .number_format($order->selling_price_pesewas / 100, 2)
                    .") has failed {$attempts} times. Check Paystack keys/balance.",
                );
            }
        }
    }
}
