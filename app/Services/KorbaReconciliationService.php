<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\Providers\KorbaApiClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Resolve accepted/uncertain Korba submissions only from its authenticated status API. */
class KorbaReconciliationService
{
    public function __construct(
        private readonly KorbaApiClient $korba,
        private readonly RefundService $refunds,
        private readonly SmsService $sms,
    ) {}

    public function reconcile(int $orderId): ?DeliveryState
    {
        $order = Order::with(['product', 'customer'])->find($orderId);

        if (! $order
            || $order->status !== OrderStatus::Processing
            || $order->delivery_provider !== 'korba'
            || ! in_array($order->delivery_state, [DeliveryState::Accepted, DeliveryState::Unknown], true)) {
            return null;
        }

        $response = $this->korba->lookupStatus($order->reference);
        $body = $response['body'] ?? null;

        if ($response['http_status'] < 200 || $response['http_status'] >= 300
            || ! is_array($body)
            || ($body['success'] ?? false) !== true
            || ! hash_equals($order->reference, (string) ($body['transaction_id'] ?? ''))) {
            return null;
        }

        $status = strtolower((string) ($body['status'] ?? ''));
        $providerReference = (string) ($body['korba_trans_id'] ?? $order->reference);
        $message = mb_substr((string) ($body['message'] ?? 'Korba status checked.'), 0, 500);

        if ($status === 'success') {
            $amount = KorbaApiClient::amountPesewas($body['amount'] ?? null);

            if ($amount === false || $amount !== (int) $order->base_price_pesewas) {
                Log::warning('Korba status amount did not match the order cost snapshot', [
                    'order' => $order->reference,
                    'expected_pesewas' => $order->base_price_pesewas,
                    'received' => $body['amount'] ?? null,
                ]);

                return null;
            }

            $updated = $this->pendingKorbaOrder($order)->update([
                'status' => OrderStatus::Delivered->value,
                'delivery_state' => DeliveryState::Delivered->value,
                'provider_reference' => $providerReference,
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

        if ($status === 'failed') {
            $updated = $this->pendingKorbaOrder($order)->update([
                'status' => OrderStatus::Failed->value,
                'delivery_state' => DeliveryState::Rejected->value,
                'provider_reference' => $providerReference,
                'delivery_message' => $message,
                'failure_reason' => $message ?: 'Korba confirmed delivery failure.',
            ]);

            if ($updated) {
                $failed = Order::with(['product', 'customer'])->find($orderId);

                try {
                    $this->refunds->refund($failed, $failed->failure_reason);
                } catch (Throwable $e) {
                    Log::critical('Korba failure refund needs owner attention', [
                        'order' => $failed->reference,
                        'exception' => $e::class,
                    ]);
                }

                return DeliveryState::Rejected;
            }
        }

        return null;
    }

    private function pendingKorbaOrder(Order $order)
    {
        return Order::query()
            ->whereKey($order->id)
            ->where('status', OrderStatus::Processing->value)
            ->where('delivery_provider', 'korba')
            ->whereIn('delivery_state', [DeliveryState::Accepted->value, DeliveryState::Unknown->value]);
    }
}
