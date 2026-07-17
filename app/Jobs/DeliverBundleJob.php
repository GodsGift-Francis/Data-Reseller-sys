<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\DataProvider;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Services\SmsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivery is queued, never done in the request. The customer's confirmation must
 * not wait on an upstream API, and a slow provider must not become a timeout the
 * customer reads as a failed purchase.
 *
 * The failure model is the important part:
 *   transient (5xx, timeout)  -> retry with backoff, up to 4 times over ~10 minutes
 *   permanent (4xx, no code)  -> stop immediately and refund. Retrying a refusal
 *                                the upstream already understood wastes time and,
 *                                if their duplicate guard is weak, risks a double load.
 */
class DeliverBundleJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [15, 60, 300];

    public function __construct(public readonly int $orderId)
    {
        /* A paid customer never waits behind a marketing blast. */
        $this->onQueue('delivery');
    }

    public function handle(
        DataProvider $provider,
        OrderService $orders,
        RefundService $refunds,
        SmsService $sms,
    ): void {
        $order = Order::with(['product.network', 'customer'])->find($this->orderId);

        if (! $order) {
            return;
        }

        /* Idempotency. A retried or duplicated job must never load a bundle twice. */
        if ($order->status !== OrderStatus::Paid) {
            Log::info('DeliverBundleJob skipped: order not in paid state', [
                'order' => $order->reference,
                'status' => $order->status->value,
            ]);

            return;
        }

        $order->update([
            'status' => OrderStatus::Processing,
            'delivery_attempts' => $order->delivery_attempts + 1,
        ]);

        try {
            $result = $provider->deliver($order);
        } catch (DeliveryException $e) {
            if ($e->permanent) {
                /* No amount of retrying fixes this. Give the money back now. */
                $orders->markFailed($order, $e->getMessage());
                $this->refundQuietly($refunds, $order, $e->getMessage());

                return;   /* Swallowed deliberately: the job succeeded at doing the right thing. */
            }

            $order->update(['status' => OrderStatus::Paid]);   /* Allow the retry. */

            throw $e;
        }

        if ($result['success']) {
            $order->update(['provider_reference' => $result['reference'] ?? null]);
            $orders->markDelivered($order);

            $sms->send(
                $order->recipient_msisdn,
                'Datari: your ' . $order->product->volume_label
                . ' is loaded. Ref ' . $order->reference . '. Thank you.',
            );

            return;
        }

        $order->update(['status' => OrderStatus::Paid]);

        throw new DeliveryException($result['message'] ?? 'Provider delivery failed');
    }

    /**
     * Last attempt has been used. The money is ours and the bundle is not theirs.
     * Refund without being asked.
     */
    public function failed(Throwable $e): void
    {
        $order = Order::with(['product', 'customer'])->find($this->orderId);

        if (! $order) {
            return;
        }

        app(OrderService::class)->markFailed($order, $e->getMessage());

        $this->refundQuietly(app(RefundService::class), $order, 'Delivery failed after ' . $this->tries . ' attempts.');
    }

    /** A refund that itself fails must be loud in the logs, not fatal in the queue. */
    private function refundQuietly(RefundService $refunds, Order $order, string $reason): void
    {
        try {
            $refunds->refund($order, $reason);
        } catch (Throwable $e) {
            Log::critical('AUTO-REFUND FAILED. Customer is out of pocket. Refund by hand.', [
                'order' => $order->reference,
                'amount_pesewas' => $order->selling_price_pesewas,
                'customer' => $order->customer->msisdn,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
