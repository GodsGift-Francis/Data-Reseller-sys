<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\DeliveryResolutionService;
use App\Services\SettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Asks the provider what became of an accepted order, with backoff, until it
 * confirms delivered/failed or the timeout runs out.
 *
 * The webhook may resolve the order first; every run re-reads the status and
 * exits quietly if the order is no longer processing, and resolution itself is
 * conditional, so poll-vs-webhook races resolve exactly once.
 *
 * Timeout means: accepted long ago, never confirmed. The customer cannot wait
 * forever on our say-so, so the order fails and auto-refunds. The default is
 * generous (90 minutes) because the slowest credible failover quotes ~43.
 */
class PollDeliveryStatusJob implements ShouldQueue
{
    use Queueable;

    /* Rescheduling is manual (delay grows with attempts); one try per run. */
    public int $tries = 1;

    public function __construct(public readonly int $orderId)
    {
        $this->onQueue('delivery');
    }

    public function handle(
        DataProvider $provider,
        DeliveryResolutionService $resolution,
        SettingsService $settings,
    ): void {
        $order = Order::with(['product.network', 'customer'])->find($this->orderId);

        if (! $order || $order->status !== OrderStatus::Processing) {
            return;   /* Webhook (or a refund) already resolved it. */
        }

        $timeoutMinutes = max(1, (int) $settings->get('delivery.poll_timeout_minutes', 90));
        $acceptedAt = $order->delivery_accepted_at ?? $order->paid_at ?? $order->created_at;

        if ($acceptedAt !== null && $acceptedAt->lt(now()->subMinutes($timeoutMinutes))) {
            Log::error('Delivery confirmation timed out; refunding', [
                'order' => $order->reference,
                'provider' => $order->delivery_provider,
                'accepted_at' => $acceptedAt->toIso8601String(),
            ]);

            $resolution->resolve($order, [
                'state' => DeliveryState::Failed,
                'message' => "Provider did not confirm delivery within {$timeoutMinutes} minutes.",
                'provider' => $order->delivery_provider,
                'permanent' => true,
            ]);

            return;
        }

        Order::whereKey($order->getKey())
            ->where('status', OrderStatus::Processing->value)
            ->update([
                'delivery_checked_at' => now(),
                'delivery_poll_attempts' => DB::raw('delivery_poll_attempts + 1'),
            ]);

        $order->refresh()->load(['product.network', 'customer']);

        try {
            $result = $provider->checkStatus($order);
        } catch (DeliveryException $e) {
            /* The status endpoint being down says nothing about the bundle.
               Back off and ask again; only the timeout may refund. */
            Log::warning('Delivery status poll failed; will retry', [
                'order' => $order->reference,
                'error' => $e->getMessage(),
            ]);

            $this->reschedule($order, $settings);

            return;
        }

        if ($result['state'] === DeliveryState::Processing) {
            $resolution->resolve($order, $result);
            $this->reschedule($order->fresh() ?? $order, $settings);

            return;
        }

        /* Delivered, or final failure. A failoverable failure at poll time is
           still final for THIS order: the provider accepted it, so buying it
           again elsewhere could double-load. Refund, do not fail over. */
        $resolution->resolve($order, $result);
    }

    private function reschedule(Order $order, SettingsService $settings): void
    {
        if ($order->status !== OrderStatus::Processing) {
            return;
        }

        $initial = max(1, (int) $settings->get('delivery.poll_initial_seconds', 30));
        $max = max($initial, (int) $settings->get('delivery.poll_max_seconds', 300));
        $attempts = max(0, (int) $order->delivery_poll_attempts);
        $delay = min($max, $initial * (2 ** min($attempts, 10)));

        /* Sync driver ignores delays: rescheduling would recurse now.
           The every-minute sweep re-polls stranded processing orders. */
        if (config('queue.default') !== 'sync') {
            self::dispatch($order->id)->delay(now()->addSeconds($delay));
        }
    }
}
