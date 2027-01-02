<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Exceptions\OrdersClosedException;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OrderService
{
    /**
     * Creating an order snapshots both prices onto the row. If the product's
     * price changes tomorrow, this order still says what was actually charged
     * and what it actually cost.
     */
    public function __construct(
        private readonly MsisdnService $msisdns,
        private readonly SettingsService $settings,
    ) {}

    public function place(
        Customer $customer,
        Product $product,
        string $recipientMsisdn,
        OrderChannel $channel = OrderChannel::Portal,
    ): Order {
        /* Sprint 6 kill switch. One setting stops all new orders across every channel,
           so a bad night upstream or a runaway bug can be halted in one click without
           a deploy. */
        if (! $this->settings->get('orders.enabled', true)) {
            throw new OrdersClosedException('Ordering is temporarily closed. Please try again later.');
        }

        /* Sprint 6 blast-radius cap. During soft launch a bug must not be able to
           drain the float overnight, so the number of orders per day is bounded.
           0 means no cap.
           F5 decision: the cap counts money-at-risk orders only — paid today and
           still paid/processing/delivered. Pending checkouts never touched the
           float, and refunded/failed orders gave the money back, so neither may
           close the shop. (A burst of abandoned pendings closing sales was the
           old behaviour; float protection is the point of the cap.) */
        $cap = (int) $this->settings->get('orders.daily_cap', 0);

        $moneyAtRiskToday = Order::whereDate('paid_at', today())
            ->whereIn('status', [
                OrderStatus::Paid->value,
                OrderStatus::Processing->value,
                OrderStatus::Delivered->value,
            ])
            ->count();

        if ($cap > 0 && $moneyAtRiskToday >= $cap) {
            throw new OrdersClosedException('We have hit today\'s order limit. Please try again tomorrow.');
        }

        /* Last line of defence. Callers validate too, but an order is money and a
           bundle loaded onto a mistyped number is not recoverable. */
        $recipient = $this->msisdns->normalise($recipientMsisdn);

        if ($recipient === '') {
            throw new InvalidArgumentException("Not a valid Ghana number: {$recipientMsisdn}");
        }

        if (! $product->is_active) {
            throw new InvalidArgumentException("Bundle {$product->sku} is not on sale.");
        }

        return DB::transaction(function () use ($customer, $product, $recipient, $channel): Order {
            return Order::create([
                'reference' => $this->generateReference(),
                'customer_id' => $customer->id,
                'product_id' => $product->id,
                'recipient_msisdn' => $recipient,
                'status' => OrderStatus::Pending,
                'channel' => $channel,
                'base_price_pesewas' => $product->base_price_pesewas,
                'selling_price_pesewas' => $product->selling_price_pesewas,
            ]);
        });
    }

    /**
     * Marking an order paid is the one place two requests genuinely race: Paystack's
     * server webhook and the customer's browser redirect both arrive within a second
     * of each other, and a plain "if pending, then credit" lets both through, double
     * counting lifetime value and dispatching delivery twice.
     *
     * So the transition is a single conditional UPDATE. Only the request that flips
     * the row from pending to paid gets a truthy return and does the crediting; the
     * loser sees zero affected rows and does nothing. This is safe without an explicit
     * lock because the database serialises the two UPDATEs on the same row for us.
     *
     * @return bool true if this call performed the transition, false if it was a no-op
     */
    public function markPaid(Order $order, ?string $paymentReference = null): bool
    {
        return DB::transaction(function () use ($order, $paymentReference): bool {
            $transitioned = Order::whereKey($order->getKey())
                ->where('status', OrderStatus::Pending->value)
                ->update([
                    'status' => OrderStatus::Paid->value,
                    'payment_reference' => $paymentReference,
                    'paid_at' => now(),
                ]);

            if ($transitioned === 0) {
                return false;   /* Someone else already paid this order. Do nothing. */
            }

            /* Only the winner credits, so lifetime value counts each payment once. */
            $order->customer->increment('orders_count');
            $order->customer->increment('lifetime_value_pesewas', $order->selling_price_pesewas);
            $order->customer->update(['last_ordered_at' => now()]);

            $order->refresh();

            return true;
        });
    }

    /**
     * Conditional like markPaid: the provider webhook, the status poller and a
     * retried delivery job can all try to resolve the same order in the same
     * second. Only the caller that flips the row gets true, and only that
     * caller sends the SMS / triggers the refund.
     */
    public function markDelivered(Order $order, ?string $providerReference = null, ?string $provider = null): bool
    {
        $transitioned = Order::whereKey($order->getKey())
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Processing->value])
            ->update(array_filter([
                'status' => OrderStatus::Delivered->value,
                'delivered_at' => now(),
                'provider_reference' => $providerReference,
                'delivery_provider' => $provider,
            ], fn ($v) => $v !== null));

        if ($transitioned > 0) {
            $order->refresh();
        }

        return $transitioned > 0;
    }

    public function markFailed(Order $order, string $reason): bool
    {
        $transitioned = Order::whereKey($order->getKey())
            ->whereIn('status', [
                OrderStatus::Paid->value,
                OrderStatus::Processing->value,
            ])
            ->update([
                'status' => OrderStatus::Failed->value,
                'failure_reason' => $reason,
            ]);

        if ($transitioned > 0) {
            $order->refresh();
        }

        return $transitioned > 0;
    }

    /** Provider accepted; final confirmation is still outstanding. */
    public function markProcessing(Order $order, ?string $providerReference = null, ?string $provider = null): bool
    {
        $transitioned = Order::whereKey($order->getKey())
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Processing->value])
            ->update(array_filter([
                'status' => OrderStatus::Processing->value,
                'provider_reference' => $providerReference,
                'delivery_provider' => $provider,
                'delivery_accepted_at' => $order->delivery_accepted_at ?? now(),
            ], fn ($v) => $v !== null));

        if ($transitioned > 0) {
            $order->refresh();
        }

        return $transitioned > 0;
    }

    /** DTR-8UPPERCASE. Short enough to read aloud over the phone. */
    private function generateReference(): string
    {
        do {
            $reference = 'DTR-'.Str::upper(Str::random(8));
        } while (Order::where('reference', $reference)->exists());

        return $reference;
    }
}
