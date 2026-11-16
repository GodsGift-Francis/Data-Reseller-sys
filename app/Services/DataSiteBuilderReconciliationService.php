<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Providers\DataSiteBuilderApiClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Poll authenticated supplier status; never resubmit a purchase with an unknown outcome. */
class DataSiteBuilderReconciliationService
{
    public function __construct(
        private readonly DataSiteBuilderApiClient $api,
        private readonly RefundService $refunds,
        private readonly SmsService $sms,
    ) {}

    public function reconcile(int $orderId): ?DeliveryState
    {
        $order = Order::with(['product', 'customer'])->find($orderId);

        if (! $order
            || $order->status !== OrderStatus::Processing
            || $order->delivery_provider !== 'datasitebuilder'
            || ! in_array($order->delivery_state, [DeliveryState::Accepted, DeliveryState::Unknown], true)
            || ! $this->api->isConfigured()) {
            return null;
        }

        try {
            if (filled($order->provider_reference)) {
                $response = $this->api->orderStatus((string) $order->provider_reference);
                $data = $this->statusData($response, (string) $order->provider_reference);
            } else {
                $response = $this->api->findByClientReference($order->reference);
                $match = $this->findClientOrder($response['body'] ?? null, $order->reference);
                if ($match === null) {
                    return null;
                }

                $supplierReference = trim((string) ($match['reference'] ?? ''));
                if ($supplierReference === '') {
                    return null;
                }

                $data = $this->statusData(['http_status' => 200, 'body' => ['status' => 'success', 'data' => $match]], $supplierReference);
            }
        } catch (Throwable $exception) {
            Log::notice('Data Site Builder status lookup needs another reconciliation', [
                'order' => $order->reference,
                'exception' => $exception::class,
            ]);

            return null;
        }

        if ($data === null) {
            return null;
        }

        $status = strtolower((string) ($data['status'] ?? ''));
        $supplierReference = trim((string) ($data['reference'] ?? $order->provider_reference ?? ''));
        $message = mb_substr((string) ($data['message'] ?? 'Supplier status checked.'), 0, 500);

        if ($status === 'completed') {
            $updated = $this->pendingOrder($order)->update([
                'status' => OrderStatus::Delivered->value,
                'delivery_state' => DeliveryState::Delivered->value,
                'provider_reference' => $supplierReference ?: null,
                'delivery_message' => $message,
                'delivered_at' => now(),
            ]);

            if ($updated) {
                $fresh = Order::with('product')->find($orderId);
                $this->sms->send($fresh->recipient_msisdn, 'Datari: your '.$fresh->product->volume_label
                    .' is loaded. Ref '.$fresh->reference.'. Thank you.');

                return DeliveryState::Delivered;
            }
        }

        if (in_array($status, ['failed', 'refunded'], true)) {
            $updated = $this->pendingOrder($order)->update([
                'status' => OrderStatus::Failed->value,
                'delivery_state' => DeliveryState::Rejected->value,
                'provider_reference' => $supplierReference ?: null,
                'delivery_message' => $message,
                'failure_reason' => $message ?: 'Supplier confirmed the delivery failed.',
            ]);

            if ($updated) {
                $failed = Order::with(['product', 'customer'])->find($orderId);
                try {
                    $this->refunds->refund($failed, $failed->failure_reason);
                } catch (Throwable $exception) {
                    Log::critical('Data Site Builder failure refund needs owner attention', [
                        'order' => $failed->reference,
                        'exception' => $exception::class,
                    ]);
                }

                return DeliveryState::Rejected;
            }
        }

        return null;
    }

    private function statusData(array $response, string $expectedReference): ?array
    {
        $body = $response['body'] ?? null;
        $data = is_array($body) ? ($body['data'] ?? null) : null;

        if (($response['http_status'] ?? 0) < 200 || ($response['http_status'] ?? 0) >= 300
            || ! is_array($body) || ($body['status'] ?? null) !== 'success' || ! is_array($data)
            || ! hash_equals($expectedReference, (string) ($data['reference'] ?? ''))) {
            return null;
        }

        return $data;
    }

    private function findClientOrder(mixed $body, string $clientReference): ?array
    {
        if (! is_array($body) || ($body['status'] ?? null) !== 'success') {
            return null;
        }

        $matches = [];
        $walk = function (mixed $node) use (&$walk, &$matches, $clientReference): void {
            if (! is_array($node)) {
                return;
            }

            $returnedClientReference = $node['client_reference'] ?? $node['ref_number'] ?? $node['client_ref'] ?? null;
            if (is_scalar($returnedClientReference) && hash_equals($clientReference, (string) $returnedClientReference)) {
                $matches[] = $node;
            }

            foreach ($node as $value) {
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($body['data'] ?? null);

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function pendingOrder(Order $order)
    {
        return Order::query()
            ->whereKey($order->id)
            ->where('status', OrderStatus::Processing->value)
            ->where('delivery_provider', 'datasitebuilder')
            ->whereIn('delivery_state', [DeliveryState::Accepted->value, DeliveryState::Unknown->value]);
    }
}
