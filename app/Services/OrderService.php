<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Exceptions\OrdersClosedException;
use App\Services\Providers\KorbaApiClient;
use App\Services\Providers\KorbaDataProvider;
use App\Services\Providers\DataSiteBuilderDataProvider;
use App\Services\Providers\DataSiteBuilderApiClient;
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
        private readonly KorbaApiClient $korba,
        private readonly DataSiteBuilderApiClient $dataSiteBuilder,
        private readonly PaymentService $payments,
    ) {
    }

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

        $deliveryDriver = (string) $this->settings->get('delivery.driver', 'mock');

        /* Never accept money while the provider is mock, generic, or otherwise
           unverified. MockDataProvider deliberately reports a simulated delivery;
           treating that as real would charge the customer without sending data. */
        if (! in_array($deliveryDriver, ['korba', 'datasitebuilder'], true)) {
            throw new OrdersClosedException('Ordering is temporarily unavailable while live bundle delivery is being configured. Please try again later.');
        }

        $product->loadMissing('network');

        $providerConfigured = $deliveryDriver === 'korba'
            ? $this->korba->isConfigured()
            : $this->dataSiteBuilder->isConfigured();
        $paymentModeMatches = $deliveryDriver === 'korba'
            ? $this->payments->matchesKorbaEnvironment($this->korba->environment())
            : $this->payments->matchesDataSiteBuilderEnvironment($this->dataSiteBuilder->environment());
        $networkSupported = $deliveryDriver === 'korba'
            ? KorbaDataProvider::supportsNetwork((string) $product->network?->code)
            : DataSiteBuilderDataProvider::supportsNetwork((string) $product->network?->code);

        if (! $providerConfigured
            || ! $paymentModeMatches
            || blank($product->provider_code)
            || $product->base_price_pesewas <= 0
            || intdiv(((int) $product->selling_price_pesewas) * 9805, 10000) <= (int) $product->base_price_pesewas
            || ! $networkSupported) {
            throw new OrdersClosedException('Ordering is temporarily unavailable while delivery is being configured. Please try again later.');
        }

        /* Sprint 6 blast-radius cap. During soft launch a bug must not be able to
           drain the float overnight, so the number of new orders per day is bounded.
           0 means no cap. */
        $cap = (int) $this->settings->get('orders.daily_cap', 0);

        if ($cap > 0 && Order::whereDate('created_at', today())->count() >= $cap) {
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
     * @return bool  true if this call performed the transition, false if it was a no-op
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

    public function markDelivered(Order $order): Order
    {
        $order->update([
            'status' => OrderStatus::Delivered,
            'delivered_at' => now(),
        ]);

        return $order->fresh();
    }

    public function markFailed(Order $order, string $reason): Order
    {
        $order->update([
            'status' => OrderStatus::Failed,
            'failure_reason' => $reason,
        ]);

        return $order->fresh();
    }

    /** SDG-8UPPERCASE. Short enough to read aloud over the phone. */
    private function generateReference(): string
    {
        do {
            $reference = 'SDG-' . Str::upper(Str::random(8));
        } while (Order::where('reference', $reference)->exists());

        return $reference;
    }
}
