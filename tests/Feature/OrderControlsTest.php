<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Exceptions\OrdersClosedException;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\OrderService;
use App\Services\SettingsService;

/**
 * Sprint 6. The kill switch and the daily cap are what stop a bad night or a bug from
 * draining the float, so they are tested at the one place every channel funnels through.
 */
beforeEach(function () {
    $network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);

    $this->product = Product::create([
        'network_id' => $network->id,
        'sku' => 'MTN-1GB-30D',
        'name' => 'MTN 1GB',
        'volume_mb' => 1000,
        'validity_days' => 30,
        'base_price_pesewas' => 400,
        'selling_price_pesewas' => 550,
    ]);

    $this->customer = Customer::create(['msisdn' => '+233244123456']);
    $this->orders = app(OrderService::class);
    $this->settings = app(SettingsService::class);
});

it('refuses all new orders when the kill switch is off', function () {
    $this->settings->set('orders.enabled', false, 'orders');

    expect(fn () => $this->orders->place($this->customer, $this->product, '+233244123456'))
        ->toThrow(OrdersClosedException::class);
});

it('accepts orders when the kill switch is on', function () {
    $this->settings->set('orders.enabled', true, 'orders');

    $order = $this->orders->place($this->customer, $this->product, '+233244123456');

    expect($order->reference)->toStartWith('DTR-');
});

it('stops taking orders once the daily cap of paid orders is reached', function () {
    $this->settings->set('orders.daily_cap', 2, 'orders');

    foreach (range(1, 2) as $ignored) {
        $order = $this->orders->place($this->customer, $this->product, '+233244123456');
        $this->orders->markPaid($order, 'PS-CAP');
    }

    /* The third paid order of the day must be refused, not silently queued. */
    expect(fn () => $this->orders->place($this->customer, $this->product, '+233244123456'))
        ->toThrow(OrdersClosedException::class);
});

it('does not count pending, failed or refunded orders against the daily cap', function () {
    $this->settings->set('orders.daily_cap', 1, 'orders');

    /* Abandoned checkouts and money already given back never touched the
       float for long, so they must not close the shop (finding F5). */
    foreach (range(1, 3) as $ignored) {
        $this->orders->place($this->customer, $this->product, '+233244123456');
    }

    $failed = $this->orders->place($this->customer, $this->product, '+233244123456');
    $this->orders->markPaid($failed, 'PS-FAILED');
    $failed->update(['status' => OrderStatus::Failed]);

    $refunded = $this->orders->place($this->customer, $this->product, '+233244123456');
    $this->orders->markPaid($refunded, 'PS-REFUNDED');
    $refunded->update(['status' => OrderStatus::Refunded, 'refunded_at' => now()]);

    $order = $this->orders->place($this->customer, $this->product, '+233244123456');

    expect($order->reference)->toStartWith('DTR-');
});

it('treats a cap of zero as no cap', function () {
    $this->settings->set('orders.daily_cap', 0, 'orders');

    foreach (range(1, 5) as $ignored) {
        $this->orders->place($this->customer, $this->product, '+233244123456');
    }

    expect(Order::count())->toBe(5);
});
