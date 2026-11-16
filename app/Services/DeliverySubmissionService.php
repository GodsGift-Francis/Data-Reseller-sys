<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class DeliverySubmissionService
{
    public function submit(int $orderId, DataProvider $provider): ?DeliveryState
    {
        // A single conditional update claims submission before any external call.
        // If the worker dies after this point, the outcome remains unknown, so a
        // restarted/duplicate job cannot spend again or assume a refund is safe.
        $claimed = Order::whereKey($orderId)->where('status', OrderStatus::Paid->value)
            ->whereNotNull('paid_at')->whereNull('refunded_at')
            ->where(function ($query) {
                $query->whereIn('delivery_state', [DeliveryState::Retryable->value, DeliveryState::Rejected->value])
                    ->orWhere(fn ($query) => $query->whereNull('delivery_state')->where('delivery_attempts', 0));
            })->update([
                'status' => OrderStatus::Processing->value,
                'delivery_state' => DeliveryState::Unknown->value,
                'delivery_provider' => $provider->name(),
                'delivery_submitted_at' => now(),
                'delivery_message' => 'Submission started; final outcome not confirmed.',
                'delivery_attempts' => DB::raw('delivery_attempts + 1'),
                'provider_reference' => null,
            ]);

        if (! $claimed) {
            return null;
        }

        $order = Order::with(['product.network', 'customer'])->findOrFail($orderId);
        try {
            $result = $provider->deliver($order);
            $state = DeliveryState::fromResult($result);
        } catch (DeliveryException $e) {
            $state = $e->permanent ? DeliveryState::Rejected
                : ($e->safeToRetry ? DeliveryState::Retryable : DeliveryState::Unknown);
            $result = ['reference' => null, 'message' => $state === DeliveryState::Unknown
                ? 'Uncertain supplier outcome. Reconcile before retrying or refunding.' : $e->getMessage()];
        } catch (Throwable $e) {
            $state = DeliveryState::Unknown;
            $result = ['reference' => null, 'message' => 'Uncertain supplier outcome. Reconcile before retrying or refunding.'];
            Log::warning('Delivery submission needs reconciliation', ['order' => $order->reference, 'exception' => $e::class]);
        }

        $status = match ($state) {
            DeliveryState::Delivered => OrderStatus::Delivered,
            DeliveryState::Rejected => OrderStatus::Failed,
            DeliveryState::Retryable => OrderStatus::Paid,
            default => OrderStatus::Processing,
        };
        // A future verified callback must use its own conditional transition. Do
        // not overwrite an order another path has already finalized.
        $updated = Order::whereKey($orderId)->where('status', OrderStatus::Processing->value)
            ->where('delivery_state', DeliveryState::Unknown->value)->update([
                'status' => $status->value,
                'delivery_state' => $state->value,
                'delivery_provider' => $result['provider'] ?? $provider->name(),
                'provider_reference' => $result['reference'] ?? null,
                'delivery_message' => $result['message'] ?? null,
                'failure_reason' => $state === DeliveryState::Rejected ? ($result['message'] ?? 'Supplier rejected delivery.') : null,
                'delivered_at' => $state === DeliveryState::Delivered ? now() : null,
            ]);

        return $updated ? $state : null;
    }
}
