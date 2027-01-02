<?php

declare(strict_types=1);

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryException;
use App\Jobs\DeliverBundleJob;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\DeliveryResolutionService;
use App\Services\OrderService;
use App\Services\RefundService;
use App\Services\SettingsService;
use App\Services\SmsService;
use Illuminate\Support\Facades\Http;

/**
 * The failure path. A customer whose money left and whose bundle never arrived is
 * how a data business dies in Ghana, so this is tested harder than the happy path.
 */
beforeEach(function () {
    config()->set('services.paystack.secret', 'sk_test_secret');

    $network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);

    $this->product = Product::create([
        'network_id' => $network->id,
        'sku' => 'MTN-1GB-30D',
        'provider_code' => 'MTN1GB',
        'name' => 'MTN 1GB',
        'volume_mb' => 1000,
        'validity_days' => 30,
        'base_price_pesewas' => 400,
        'selling_price_pesewas' => 550,
    ]);

    $this->customer = Customer::create(['msisdn' => '+233244123456']);

    $this->order = app(OrderService::class)->place($this->customer, $this->product, '+233244123456');

    app(OrderService::class)->markPaid($this->order, 'PS-123');
    $this->order->refresh();

    $this->mock(SmsService::class, fn ($m) => $m->shouldReceive('send')->andReturnTrue());
});

it('refunds automatically when the provider permanently rejects the order', function () {
    Http::fake(['api.paystack.co/refund' => Http::response(['data' => ['id' => 991, 'status' => 'processed']], 200)]);

    $this->app->bind(DataProvider::class, fn () => new class implements DataProvider
    {
        public function deliver(Order $order): array
        {
            throw new DeliveryException('Bundle withdrawn by the network.', permanent: true);
        }

        public function checkStatus(Order $order): array
        {
            return ['state' => DeliveryState::Failed, 'success' => false, 'reference' => null, 'message' => 'stub', 'provider' => 'stub', 'permanent' => true, 'failoverable' => false];
        }

        public function key(): string
        {
            return 'stub';
        }

        public function name(): string
        {
            return 'stub';
        }
    });

    (new DeliverBundleJob($this->order->id))->handle(
        app(DataProvider::class),
        app(OrderService::class),
        app(DeliveryResolutionService::class),
        app(SettingsService::class),
    );

    $order = $this->order->fresh();

    expect($order->status)->toBe(OrderStatus::Refunded)
        ->and($order->refunded_at)->not->toBeNull()
        ->and($order->refund_reference)->toBe('991');
});

it('takes a refunded order back out of revenue and lifetime value', function () {
    Http::fake(['api.paystack.co/refund' => Http::response(['data' => ['id' => 1, 'status' => 'processed']], 200)]);

    expect($this->customer->fresh()->lifetime_value_pesewas)->toBe(550)
        ->and(Order::revenueBearing()->count())->toBe(1);

    app(RefundService::class)->refund($this->order, 'Provider outage');

    /* A refunded order that still counts as revenue makes every report a lie. */
    expect($this->customer->fresh()->lifetime_value_pesewas)->toBe(0)
        ->and($this->customer->fresh()->orders_count)->toBe(0)
        ->and(Order::revenueBearing()->count())->toBe(0);
});

it('refuses to refund twice', function () {
    Http::fake(['api.paystack.co/refund' => Http::response(['data' => ['id' => 1, 'status' => 'processed']], 200)]);

    $refunds = app(RefundService::class);

    $refunds->refund($this->order, 'First');
    $refunds->refund($this->order->fresh(), 'Second');

    /* One refund request, not two. Refunding twice is our money, gone. */
    Http::assertSentCount(1);

    expect($this->customer->fresh()->lifetime_value_pesewas)->toBe(0);
});

it('refuses to auto-refund a delivered order', function () {
    app(OrderService::class)->markDelivered($this->order);

    expect(fn () => app(RefundService::class)->refund($this->order->fresh(), 'Oops'))
        ->toThrow(RuntimeException::class);
});
