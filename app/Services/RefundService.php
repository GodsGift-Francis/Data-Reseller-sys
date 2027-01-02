<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderStatus;
use App\Jobs\RetryRefundJob;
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
 * Paystack refunds are asynchronous (docs: pending -> processing -> processed
 * or failed, with refund.pending/processing/processed/failed webhooks). The
 * Sprint 2 test drills proved the trap: marking the order refunded on refund
 * *accept* strands the customer if the processor later fails it — the retry
 * sweep never sees it. So accept only moves the order to refund_pending with
 * the provider refund id/reference/status recorded; refund.* webhooks and the
 * refunds:retry polling sweep resolve it. Only `processed` is refunded
 * (refunded_at, lifetime-value decrement, customer SMS). A `failed` refund
 * goes back to failed, alerts the owner, and re-enters the retry sweep.
 *
 * If the refund call itself fails, the order stays failed + unrefunded and the
 * retry sweep keeps trying with backoff — see RetryRefundJob. Every attempt
 * is counted on the order so the sweep can back off, alert the owner, and text
 * the customer that we are sorting it.
 */
class RefundService
{
    /** Paystack refund statuses that mean the money is still in flight. */
    private const PENDING_STATUSES = ['pending', 'processing'];

    /** Paystack refund statuses that mean this attempt will not land. */
    private const FAILED_STATUSES = ['failed', 'needs-attention'];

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

        if ($order->status === OrderStatus::RefundPending) {
            return $order;   /* A refund is already in flight at Paystack. */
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

        /* Our own refund reference (Paystack: 8-64 chars, unique) so the
           refund.* webhook, which carries refund_reference rather than the
           refund id, can be matched back to this attempt. */
        $providerReference = 'DTR-RFD-'.$order->id.'-'.$order->refund_attempts;

        try {
            /* Explicit timeout: a hung Paystack must not block the delivery
               queue for the 30s cURL default (rehearsal finding F4). */
            $response = Http::withToken($this->secret())
                ->acceptJson()
                ->timeout(15)
                ->post('https://api.paystack.co/refund', [
                    'transaction' => $order->payment_reference ?: $order->reference,
                    'amount' => $order->selling_price_pesewas,
                    'reference' => $providerReference,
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

        $data = (array) $response->json('data', []);

        /* Accept is not landed. Record the provider refund and let the
           status machine below decide: processed finalises, pending waits
           for webhook/poll, failed requeues. A missing status is treated as
           pending — never guess money moved. */
        $this->applyProviderStatus($order, (string) ($data['status'] ?? 'pending'), [
            'refund_provider_id' => isset($data['id']) ? (string) $data['id'] : null,
            'refund_provider_reference' => (string) ($data['reference'] ?? $providerReference),
            'refund_reason' => $reason,
            'refund_requested_at' => now(),
        ]);

        return $order->fresh() ?? $order;
    }

    /**
     * Apply a Paystack refund status from the create response, a refund.*
     * webhook, or the polling sweep. Conditional transitions only: the caller
     * that flips the row is the only one that decrements lifetime value,
     * texts the customer, alerts the owner, or requeues a retry — duplicate
     * webhooks and webhook/poll races resolve exactly once.
     *
     * @param  array<string,mixed>  $fields  provider fields to record alongside
     * @return bool whether this call performed the transition
     */
    public function applyProviderStatus(Order $order, string $providerStatus, array $fields = []): bool
    {
        $order->loadMissing(['customer', 'product']);
        $status = strtolower(trim($providerStatus));

        if ($status === 'processed') {
            return $this->markProcessed($order, $fields);
        }

        if (in_array($status, self::FAILED_STATUSES, true)) {
            return $this->markFailed($order, $status, $fields);
        }

        /* pending / processing / anything unknown: still in flight. Unknown
           is never guessed as landed or failed. */
        $updated = Order::whereKey($order->getKey())
            ->whereNull('refunded_at')
            ->where('status', '!=', OrderStatus::Delivered->value)
            ->update(array_merge($fields, [
                'status' => OrderStatus::RefundPending->value,
                'refund_status' => in_array($status, self::PENDING_STATUSES, true) ? $status : 'pending',
                'refund_checked_at' => now(),
                'refund_failure_reason' => null,
            ]));

        if ($updated > 0 && $order->status !== OrderStatus::RefundPending) {
            /* Tell them it is on its way before they have to ask — but do not
               claim it has landed. The processed SMS says that. */
            $this->sms->send(
                $order->customer->msisdn,
                "Datari: your {$order->product->volume_label} could not be delivered, so we have started your refund of GHS "
                .number_format($order->selling_price_pesewas / 100, 2)
                .". We will text you when it lands. Ref {$order->reference}.",
            );
        }

        return $updated > 0;
    }

    /**
     * Handle a signed Paystack refund.* webhook event. Payload (docs):
     * data.status, data.transaction_reference, data.refund_reference,
     * data.amount, data.currency. Returns a short outcome for the response.
     *
     * @param  array<string,mixed>  $data
     */
    public function handleWebhookEvent(string $event, array $data): string
    {
        $order = $this->findForWebhook($data);

        if (! $order) {
            Log::warning('Paystack refund webhook for unknown order', [
                'event' => $event,
                'transaction_reference' => $data['transaction_reference'] ?? null,
                'refund_reference' => $data['refund_reference'] ?? null,
            ]);

            return 'Unknown refund';
        }

        /* Cheap defence beyond the signature: a refund event for a different
           amount/currency than we charged must not finalise anything. */
        if (isset($data['amount']) && (int) $data['amount'] !== $order->selling_price_pesewas) {
            Log::critical('Paystack refund webhook amount mismatch; not applying', [
                'order' => $order->reference,
                'expected' => $order->selling_price_pesewas,
                'received' => $data['amount'],
            ]);

            return 'Amount mismatch';
        }

        if (isset($data['currency']) && strtoupper((string) $data['currency']) !== 'GHS') {
            Log::critical('Paystack refund webhook currency mismatch; not applying', [
                'order' => $order->reference,
                'received' => $data['currency'],
            ]);

            return 'Currency mismatch';
        }

        $status = (string) ($data['status'] ?? str_replace('refund.', '', $event));

        $fields = array_filter([
            'refund_provider_id' => isset($data['id']) ? (string) $data['id'] : null,
            'refund_provider_reference' => $data['refund_reference'] ?? null,
        ], fn ($value): bool => $value !== null && $value !== '');

        $transitioned = $this->applyProviderStatus($order, $status, $fields);

        return $transitioned ? 'OK' : 'Already processed';
    }

    /**
     * Poll Paystack for refunds still pending (webhook fallback). Called by
     * the refunds:retry sweep. Returns how many were checked.
     */
    public function pollPendingRefunds(int $limit = 100): int
    {
        $pending = self::pendingQuery()
            ->with(['customer', 'product'])
            ->where(function (Builder $query): void {
                $query->whereNull('refund_checked_at')
                    ->orWhere('refund_checked_at', '<', now()->subMinutes(15));
            })
            ->orderBy('refund_requested_at')
            ->limit($limit)
            ->get();

        foreach ($pending as $order) {
            $this->pollOne($order);
        }

        return $pending->count();
    }

    private function pollOne(Order $order): void
    {
        try {
            $request = Http::withToken($this->secret())->acceptJson()->timeout(15);

            $response = $order->refund_provider_id
                ? $request->get('https://api.paystack.co/refund/'.$order->refund_provider_id)
                : $request->get('https://api.paystack.co/refund', ['reference' => $order->refund_provider_reference]);
        } catch (ConnectionException $e) {
            Log::warning('Refund status poll could not reach Paystack', [
                'order' => $order->reference,
                'error' => $e->getMessage(),
            ]);

            return;   /* Still pending; next sweep asks again. */
        }

        if ($response->failed()) {
            Log::warning('Refund status poll rejected by Paystack', [
                'order' => $order->reference,
                'status' => $response->status(),
            ]);

            Order::whereKey($order->getKey())->update(['refund_checked_at' => now()]);

            return;
        }

        $data = $response->json('data', []);
        /* List endpoint wraps refunds in an array; fetch-by-id is an object. */
        if (is_array($data) && array_is_list($data)) {
            $data = $data[0] ?? [];
        }

        $status = (string) ($data['status'] ?? '');

        if ($status === '') {
            Order::whereKey($order->getKey())->update(['refund_checked_at' => now()]);

            return;
        }

        $this->applyProviderStatus($order, $status, array_filter([
            'refund_provider_id' => isset($data['id']) ? (string) $data['id'] : null,
            'refund_provider_reference' => $data['reference'] ?? null,
        ], fn ($value): bool => $value !== null && $value !== ''));
    }

    /** @param array<string,mixed> $fields */
    private function markProcessed(Order $order, array $fields): bool
    {
        $transitioned = DB::transaction(function () use ($order, $fields): bool {
            /* Only the caller that flips refunded_at decrements lifetime
               value, so webhook + poll + duplicate races cannot double-count. */
            $updated = Order::whereKey($order->getKey())
                ->whereNull('refunded_at')
                ->update(array_merge($fields, [
                    'status' => OrderStatus::Refunded->value,
                    'refund_status' => 'processed',
                    'refund_checked_at' => now(),
                    'refund_failure_reason' => null,
                    'refunded_at' => now(),
                    'refund_reference' => $fields['refund_provider_id'] ?? $order->refund_provider_id ?? $order->refund_reference,
                ]));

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
            return false;
        }

        $this->sms->send(
            $order->customer->msisdn,
            'Datari: your refund of GHS '.number_format($order->selling_price_pesewas / 100, 2)
            ." for {$order->product->volume_label} has been processed and returns to your wallet. Ref {$order->reference}.",
        );

        return true;
    }

    /** @param array<string,mixed> $fields */
    private function markFailed(Order $order, string $status, array $fields): bool
    {
        /* Back to failed + unrefunded: the retry sweep owns it again. The
           conditional status flip makes duplicate failure webhooks no-ops. */
        $updated = Order::whereKey($order->getKey())
            ->whereIn('status', [
                OrderStatus::RefundPending->value,
                OrderStatus::Failed->value,
                OrderStatus::Paid->value,
                OrderStatus::Processing->value,
            ])
            ->where(function (Builder $query) use ($status, $fields): void {
                /* Duplicate failure webhook for the same attempt is a no-op. */
                $query->whereNull('refund_status')
                    ->orWhere('refund_status', '!=', $status)
                    ->orWhere('refund_provider_reference', '!=', $fields['refund_provider_reference'] ?? '');
            })
            ->whereNull('refunded_at')
            ->update(array_merge($fields, [
                'status' => OrderStatus::Failed->value,
                'refund_status' => $status,
                'refund_checked_at' => now(),
                'refund_failure_reason' => "Paystack refund {$status} at the processor.",
                'refund_last_attempt_at' => now(),
                'refund_alerted_at' => now(),
            ]));

        if ($updated === 0) {
            return false;
        }

        Log::critical('PAYSTACK REFUND FAILED at processor. Customer is out of pocket; retry requeued.', [
            'order' => $order->reference,
            'refund_status' => $status,
            'amount_pesewas' => $order->selling_price_pesewas,
            'customer' => $order->customer->msisdn,
        ]);

        $alertPhone = $this->settings->get('alerts.phone');

        if ($alertPhone) {
            $this->sms->send(
                $alertPhone,
                "Datari ALERT: Paystack refund for {$order->reference} (GHS "
                .number_format($order->selling_price_pesewas / 100, 2)
                .') failed at the processor. Automatic retry requeued.',
            );
        }

        /* Requeue into the F1 retry path with backoff. */
        $order->refresh();
        RetryRefundJob::dispatch($order->id)
            ->delay(now()->addMinutes(self::retryDelayMinutes((int) $order->refund_attempts)));

        return true;
    }

    /** @param array<string,mixed> $data */
    private function findForWebhook(array $data): ?Order
    {
        $query = Order::with(['customer', 'product']);

        if (! empty($data['refund_reference'])) {
            $order = (clone $query)->where('refund_provider_reference', $data['refund_reference'])->first();
            if ($order) {
                return $order;
            }
        }

        if (! empty($data['id'])) {
            $order = (clone $query)->where('refund_provider_id', (string) $data['id'])->first();
            if ($order) {
                return $order;
            }
        }

        $transactionReference = $data['transaction_reference']
            ?? (is_array($data['transaction'] ?? null) ? ($data['transaction']['reference'] ?? null) : null);

        if ($transactionReference) {
            return $query->where(function (Builder $q) use ($transactionReference): void {
                $q->where('reference', $transactionReference)
                    ->orWhere('payment_reference', $transactionReference);
            })->first();
        }

        return null;
    }

    /**
     * Orders the retry sweep owns: paid, delivery failed, money not yet back
     * and no refund in flight. Test orders (no payment reference) are
     * excluded — there is nothing to refund through Paystack for them.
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

    /**
     * Refunds accepted by Paystack but not yet resolved by the processor.
     *
     * @return Builder<Order>
     */
    public static function pendingQuery(): Builder
    {
        return Order::query()
            ->where('status', OrderStatus::RefundPending->value)
            ->whereNull('refunded_at');
    }

    /** Pending refunds old enough to page the owner (default 72 hours). */
    public function stalePendingCount(): int
    {
        $hours = max(1, (int) $this->settings->get('refunds.pending_alert_hours', 72));

        return self::pendingQuery()
            ->where('refund_requested_at', '<', now()->subHours($hours))
            ->count();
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

    private function secret(): string
    {
        return (string) ($this->settings->get('payments.paystack_secret') ?: config('services.paystack.secret'));
    }
}
