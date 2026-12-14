<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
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

        if (! $order->canRefund()) {
            throw new RuntimeException('Delivery outcome is unresolved. Verify supplier status before refunding.');
        }

        $secret = $this->settings->get('payments.paystack_secret') ?: config('services.paystack.secret');

        $response = Http::withToken((string) $secret)
            ->acceptJson()
            ->post('https://api.paystack.co/refund', [
                'transaction' => $order->payment_reference ?: $order->reference,
                'amount' => $order->selling_price_pesewas,
                'merchant_note' => $reason,
            ]);

        if ($response->failed()) {
            Log::error('Refund request rejected by Paystack', [
                'order' => $order->reference,
                'body' => $response->json(),
            ]);

            throw new RuntimeException('Paystack refused the refund: '.$response->body());
        }

        DB::transaction(function () use ($order, $reason, $response): void {
            $order->update([
                'status' => OrderStatus::Refunded,
                'refunded_at' => now(),
                'refund_reference' => $response->json('data.id'),
                'refund_reason' => $reason,
            ]);

            /* Lifetime value must not count money we gave back. */
            $customer = $order->customer;
            $customer->decrement('lifetime_value_pesewas', $order->selling_price_pesewas);

            if ($customer->orders_count > 0) {
                $customer->decrement('orders_count');
            }
        });

        /* Tell them before they have to ask. This is the whole point. */
        $this->sms->send(
            $order->customer->msisdn,
            "Datari: your {$order->product->volume_label} could not be delivered, so we have refunded GHS "
            .number_format($order->selling_price_pesewas / 100, 2)
            .". It returns to your wallet within 24 hours. Ref {$order->reference}.",
        );

        return $order->fresh();
    }
}
