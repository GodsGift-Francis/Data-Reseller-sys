<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * When delivery fails permanently, the customer's money is with us and their
 * bundle is not with them. In Ghana that is not a support ticket, it is the end
 * of the relationship and a WhatsApp status post about us. So refunds are
 * automatic on permanent failure, not a thing someone remembers to do on Monday.
 *
 * Paystack refunds are asynchronous. We mark the order refunded when Paystack
 * accepts the request; the money lands in the customer's wallet within a day.
 *
 * If the refund call itself fails, the order stays failed + unrefunded and the
 * retry sweep (refunds:retry, scheduled) keeps trying with backoff — see
 * RetryRefundJob. Every attempt is counted on the order so the sweep can back
 * off, alert the owner, and text the customer that we are sorting it.
 */
class RefundService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly SmsService $sms,
    ) {}

    public function refund(Order $order, string $reason): Order
    {
        /* Callers vary (queue job with eager loads, Filament action without), so
           this service loads what it needs rather than trusting the caller to. With
           lazy loading set to throw off production, assuming otherwise is a crash. */
        $order->loadMissing(['customer', 'product']);
        $order->refresh()->loadMissing(['customer', 'product']);

        if ($order->refunded_at !== null) {
            return $order;   /* Idempotent. Refunding twice would be our loss. */
        }

        if ($order->paid_at === null) {
            throw new RuntimeException('Cannot refund an order that was never paid.');
        }

        if ($order->status === OrderStatus::Delivered) {
            throw new RuntimeException('Refusing to auto-refund a delivered order. Do it by hand.');
        }

        /* Count the attempt before the call: a hung or crashed call still
           counts, which is what drives backoff and alerting. */
        Order::whereKey($order->getKey())->update([
            'refund_attempts' => DB::raw('refund_attempts + 1'),
            'refund_last_attempt_at' => now(),
            'refund_reason' => $reason,
        ]);
        $order->refresh()->loadMissing(['customer', 'product']);

        $secret = $this->settings->get('payments.paystack_secret') ?: config('services.paystack.secret');

        try {
            /* Explicit timeout: a hung Paystack must not block the delivery
               queue for the 30s cURL default (rehearsal finding F4). */
            $response = Http::withToken((string) $secret)
                ->acceptJson()
                ->timeout(15)
                ->post('https://api.paystack.co/refund', [
                    'transaction' => $order->payment_reference ?: $order->reference,
                    'amount' => $order->selling_price_pesewas,
                    'merchant_note' => $reason,
                ]);
        } catch (ConnectionException $e) {
            Log::error('Refund request could not reach Paystack', [
                'order' => $order->reference,
                'attempt' => $order->refund_attempts,
                'error' => $e->getMessage(),
            ]);

            throw new RuntimeException('Could not reach Paystack to refund: '.$e->getMessage(), previous: $e);
        }

        if ($response->failed()) {
            Log::error('Refund request rejected by Paystack', [
                'order' => $order->reference,
                'attempt' => $order->refund_attempts,
                'body' => $response->json(),
            ]);

            throw new RuntimeException('Paystack refused the refund: '.$response->body());
        }

        $transitioned = DB::transaction(function () use ($order, $reason, $response): bool {
            /* Conditional: only the caller that flips refunded_at decrements
               lifetime value, so a sweep racing the original attempt cannot
               double-count even if both reached Paystack. */
            $updated = Order::whereKey($order->getKey())
                ->whereNull('refunded_at')
                ->update([
                    'status' => OrderStatus::Refunded->value,
                    'refunded_at' => now(),
                    'refund_reference' => $response->json('data.id'),
                    'refund_reason' => $reason,
                ]);

            if ($updated === 0) {
                return false;
            }

            /* Lifetime value must not count money we gave back. */
            $customer = $order->customer;
            $customer->decrement('lifetime_value_pesewas', $order->selling_price_pesewas);

            if ($customer->orders_count > 0) {
                $customer->decrement('orders_count');
            }

            return true;
        });

        if (! $transitioned) {
            return $order->fresh() ?? $order;
        }

        /* Tell them before they have to ask. This is the whole point. */
        $this->sms->send(
            $order->customer->msisdn,
            "Datari: your {$order->product->volume_label} could not be delivered, so we have refunded GHS "
            .number_format($order->selling_price_pesewas / 100, 2)
            .". It returns to your wallet within 24 hours. Ref {$order->reference}.",
        );

        return $order->fresh() ?? $order;
    }

    /**
     * Orders the retry sweep owns: paid, delivery failed, money not yet back.
     * Test orders (no payment reference) are excluded — there is nothing to
     * refund through Paystack for them.
     *
     * @return Builder<Order>
     */
    public static function retryableQuery(): Builder
    {
        return Order::query()
            ->where('status', OrderStatus::Failed->value)
            ->whereNull('refunded_at')
            ->whereNotNull('paid_at')
            ->whereNotNull('payment_reference');
    }

    /** Backoff before the next sweep attempt: 5, 10, 20, ... capped at 4 hours. */
    public static function retryDelayMinutes(int $attempts): int
    {
        return min(240, 5 * (2 ** max(0, min($attempts - 1, 6))));
    }

    public function isDueForRetry(Order $order): bool
    {
        if ($order->refund_last_attempt_at === null) {
            return true;
        }

        return $order->refund_last_attempt_at
            ->addMinutes(self::retryDelayMinutes((int) $order->refund_attempts))
            ->lte(now());
    }
}
