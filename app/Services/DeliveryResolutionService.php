<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DeliveryState;
use App\Jobs\RetryRefundJob;
use App\Models\Order;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The single place an async delivery result becomes an order transition.
 *
 * Three callers race here: the delivery job (synchronous result), the provider
 * webhook, and the status poller. All of them funnel through resolve(), and
 * every transition is a conditional UPDATE via OrderService, so exactly one
 * caller wins and only the winner sends the delivered SMS or fires the refund.
 * A duplicate webhook after delivery, or a poll that lands after the webhook,
 * is a logged no-op — never a second SMS and never a refund for a delivered
 * bundle.
 */
class DeliveryResolutionService
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly RefundService $refunds,
        private readonly SmsService $sms,
    ) {}

    /**
     * @param  array{state: DeliveryState, reference?: ?string, message?: ?string, provider?: ?string, permanent?: bool}  $result
     * @return bool true if this call transitioned the order
     */
    public function resolve(Order $order, array $result): bool
    {
        $order->loadMissing(['product', 'customer']);

        return match ($result['state']) {
            DeliveryState::Delivered => $this->delivered($order, $result),
            DeliveryState::Processing => $this->orders->markProcessing(
                $order,
                $result['reference'] ?? null,
                $result['provider'] ?? null,
            ),
            DeliveryState::Failed => $this->failed($order, $result),
        };
    }

    /** @param array{reference?: ?string, provider?: ?string} $result */
    private function delivered(Order $order, array $result): bool
    {
        if (! $this->orders->markDelivered($order, $result['reference'] ?? null, $result['provider'] ?? null)) {
            Log::info('Delivery resolution ignored: order already resolved', [
                'order' => $order->reference,
                'status' => $order->fresh()?->status->value,
            ]);

            return false;
        }

        $this->sms->send(
            $order->recipient_msisdn,
            'Datari: your '.$order->product->volume_label
            .' is loaded. Ref '.$order->reference.'. Thank you.',
        );

        return true;
    }

    /** @param array{message?: ?string} $result */
    private function failed(Order $order, array $result): bool
    {
        $reason = $result['message'] ?? 'Provider delivery failed.';

        if (! $this->orders->markFailed($order, $reason)) {
            Log::info('Delivery failure ignored: order already resolved', [
                'order' => $order->reference,
                'status' => $order->fresh()?->status->value,
            ]);

            return false;
        }

        $order = $order->fresh() ?? $order;

        /* delivery:test orders were never paid through Paystack; there is
           nothing to refund and inventing a refund against their reference
           would only fail loudly. Real paid orders always carry a
           payment_reference from markPaid. */
        if (filled($order->payment_reference)) {
            $this->refundQuietly($order, $reason);
        }

        return true;
    }

    /** A refund that itself fails must be loud in the logs, not fatal in the queue. */
    public function refundQuietly(Order $order, string $reason): void
    {
        try {
            $this->refunds->refund($order, $reason);
        } catch (Throwable $e) {
            /* F1: never leave this to a human noticing a log line. The retry
               job (and the scheduled sweep behind it) keeps trying with
               backoff, alerts the owner, and texts the customer. */
            RetryRefundJob::dispatch($order->id)->delay(now()->addMinutes(5));

            Log::critical('AUTO-REFUND FAILED. Customer is out of pocket. Retry queued.', [
                'order' => $order->reference,
                'amount_pesewas' => $order->selling_price_pesewas,
                'customer' => $order->customer->msisdn,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
