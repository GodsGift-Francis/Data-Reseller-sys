<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\DeliverySubmissionService;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Services\SmsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class DeliverBundleJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [15, 60, 300];

    public function __construct(public readonly int $orderId)
    {
        $this->onQueue('delivery');
    }

    public function handle(DataProvider $provider, OrderService $orders, RefundService $refunds, SmsService $sms): void
    {
        $state = app(DeliverySubmissionService::class)->submit($this->orderId, $provider);
        $order = Order::with(['product.network', 'customer'])->find($this->orderId);
        if (! $order || $state === null) {
            return;
        }
        if ($state === DeliveryState::Delivered) {
            $sms->send($order->recipient_msisdn, 'Datari: your '.$order->product->volume_label
                .' is loaded. Ref '.$order->reference.'. Thank you.');
        } elseif ($state === DeliveryState::Rejected) {
            $this->refundQuietly($refunds, $order, $order->failure_reason ?? 'Supplier rejected delivery.');
        } elseif ($state === DeliveryState::Retryable) {
            throw new DeliveryException('Supplier did not accept submission; retry permitted.', safeToRetry: true);
        }
        // Accepted/unknown remain processing. Supplier-specific status polling or
        // authenticated callbacks must resolve them; job retries must not resubmit.
    }

    public function failed(Throwable $e): void
    {
        $order = Order::with(['product', 'customer'])->find($this->orderId);
        if (! $order || ! $order->canRefund()) {
            return;
        }
        app(OrderService::class)->markFailed($order, 'Delivery attempts exhausted before supplier acceptance.');
        $this->refundQuietly(app(RefundService::class), $order, 'Delivery failed before supplier acceptance.');
    }

    private function refundQuietly(RefundService $refunds, Order $order, string $reason): void
    {
        try {
            $refunds->refund($order, $reason);
        } catch (Throwable $e) {
            Log::critical('Automatic refund needs owner attention', ['order' => $order->reference, 'exception' => $e::class]);
        }
    }
}
