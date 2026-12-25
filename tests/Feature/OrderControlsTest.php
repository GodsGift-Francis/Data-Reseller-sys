<?php

declare(strict_types=1);

use App\Exceptions\OrdersClosedException;
use App\Models\Customer;
use App\Models\Network;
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
    $this->enableDataSiteBuilderTestMode($this->product);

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

    expect($order->reference)->toStartWith('SDG-');
});

it('keeps orders closed while mock delivery is selected', function () {
    $this->settings->set('orders.enabled', true, 'orders');
    $this->settings->set('delivery.driver', 'mock', 'delivery');

    expect(fn () => $this->orders->place($this->customer, $this->product, '+233244123456'))
        ->toThrow(OrdersClosedException::class);
});

it('stops taking orders once the daily cap is reached', function () {
    $this->settings->set('orders.daily_cap', 2, 'orders');

    $this->orders->place($this->customer, $this->product, '+233244123456');
    $this->orders->place($this->customer, $this->product, '+233244123456');

    /* The third of the day must be refused, not silently queued. */
    expect(fn () => $this->orders->place($this->customer, $this->product, '+233244123456'))
        ->toThrow(OrdersClosedException::class);
});

it('treats a cap of zero as no cap', function () {
    $this->settings->set('orders.daily_cap', 0, 'orders');

    foreach (range(1, 5) as $ignored) {
        $this->orders->place($this->customer, $this->product, '+233244123456');
    }

    expect(App\Models\Order::count())->toBe(5);
});
