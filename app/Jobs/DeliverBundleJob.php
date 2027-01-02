<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\DeliveryResolutionService;
use App\Services\OrderService;
use App\Services\SettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivery is queued, never done in the request. The customer's confirmation must
 * not wait on an upstream API, and a slow provider must not become a timeout the
 * customer reads as a failed purchase.
 *
 * The failure model is the important part:
 *   processing (accepted)     -> stay processing; poller/webhook confirms later.
 *                                Never retry the purchase, never fail over.
 *   transient (5xx, float)    -> retry with backoff, up to 4 times over ~10 minutes
 *   permanent (bad order)     -> stop immediately and refund. Retrying a refusal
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
        DeliveryResolutionService $resolution,
        SettingsService $settings,
    ): void {
        $order = Order::with(['product.network', 'customer'])->find($this->orderId);

        if (! $order) {
            return;
        }

        /* Claim the order with a conditional UPDATE, not a read-then-write: two
           copies of this job racing must not both call the provider. Only the
           job that flips paid -> processing may buy the bundle. */
        $claimed = Order::whereKey($order->getKey())
            ->where('status', OrderStatus::Paid->value)
            ->update([
                'status' => OrderStatus::Processing->value,
                'delivery_attempts' => DB::raw('delivery_attempts + 1'),
            ]);

        if ($claimed === 0) {
            Log::info('DeliverBundleJob skipped: order not in paid state', [
                'order' => $order->reference,
                'status' => $order->status->value,
            ]);

            return;
        }

        $order->refresh()->load(['product.network', 'customer']);

        try {
            $result = $provider->deliver($order);
        } catch (DeliveryException $e) {
            if ($e->permanent) {
                /* No amount of retrying fixes this. Give the money back now. */
                $resolution->resolve($order, [
                    'state' => DeliveryState::Failed,
                    'message' => $e->getMessage(),
                    'provider' => $provider->key(),
                    'permanent' => true,
                ]);

                return;   /* Swallowed deliberately: the job succeeded at doing the right thing. */
            }

            $this->releaseForRetry($order);

            throw $e;
        }

        if ($result['state'] === DeliveryState::Processing) {
            /* Accepted. From here the purchase must never be repeated: the
               poller asks for the outcome and the webhook may beat it. */
            $resolution->resolve($order, $result);

            PollDeliveryStatusJob::dispatch($order->id)
                ->delay(now()->addSeconds(max(1, (int) $settings->get('delivery.poll_initial_seconds', 30))));

            return;
        }

        if ($result['state'] === DeliveryState::Delivered) {
            $resolution->resolve($order, $result);

            return;
        }

        /* Failed without an exception. Permanent means refund now; failoverable
           (every provider in the chain failed transiently) means job retry,
           then the failed() refund below. */
        if ($result['permanent']) {
            $resolution->resolve($order, $result);

            return;
        }

        $this->releaseForRetry($order);

        throw new DeliveryException($result['message'] ?? 'Provider delivery failed');
    }

    /** Back to paid so the queue retry can claim it again — only if still ours. */
    private function releaseForRetry(Order $order): void
    {
        Order::whereKey($order->getKey())
            ->where('status', OrderStatus::Processing->value)
            ->whereNull('delivery_accepted_at')
            ->update(['status' => OrderStatus::Paid->value]);
    }

    /**
     * Last attempt has been used. The money is ours and the bundle is not theirs.
     * Refund without being asked — but only if the order never got accepted;
     * an accepted order is resolved by polling/webhook/timeout, not here.
     */
    public function failed(Throwable $e): void
    {
        $order = Order::with(['product', 'customer'])->find($this->orderId);

        if (! $order || $order->delivery_accepted_at !== null) {
            return;
        }

        app(DeliveryResolutionService::class)->resolve($order, [
            'state' => DeliveryState::Failed,
            'message' => $e->getMessage(),
            'permanent' => true,
        ]);
    }
}
