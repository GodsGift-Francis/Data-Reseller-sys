<?php

declare(strict_types=1);

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Product;
use App\Services\OrderService;

beforeEach(function () {
    $this->network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);

    $this->product = Product::create([
        'network_id' => $this->network->id,
        'sku' => 'MTN-1GB-30D',
        'name' => 'MTN 1GB',
        'volume_mb' => 1000,
        'validity_days' => 30,
        'base_price_pesewas' => 400,
        'selling_price_pesewas' => 550,
    ]);
    $this->enableDataSiteBuilderTestMode($this->product);

    $this->customer = Customer::create(['msisdn' => '+233244123456']);
    $this->service = app(OrderService::class);
});

it('snapshots the price at order time so a later price change cannot rewrite history', function () {
    $order = $this->service->place($this->customer, $this->product, '+233244123456', OrderChannel::Whatsapp);

    $this->product->update(['selling_price_pesewas' => 700]);

    expect($order->fresh()->selling_price_pesewas)->toBe(550)
        ->and($order->fresh()->base_price_pesewas)->toBe(400);
});

it('counts lifetime value only from money actually received', function () {
    $order = $this->service->place($this->customer, $this->product, '+233244123456');

    expect($this->customer->fresh()->lifetime_value_pesewas)->toBe(0);   // pending is not revenue

    $this->service->markPaid($order, 'MOMO-123');

    expect($this->customer->fresh()->lifetime_value_pesewas)->toBe(550)
        ->and($this->customer->fresh()->orders_count)->toBe(1)
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('refuses an order against a number that is not a valid Ghana number', function () {
    expect(fn () => $this->service->place($this->customer, $this->product, '0104123456'))
        ->toThrow(InvalidArgumentException::class);
});

it('refuses to sell a bundle that is switched off', function () {
    $this->product->update(['is_active' => false]);

    expect(fn () => $this->service->place($this->customer, $this->product, '+233244123456'))
        ->toThrow(InvalidArgumentException::class);
});

it('issues a unique readable reference', function () {
    $a = $this->service->place($this->customer, $this->product, '+233244123456');
    $b = $this->service->place($this->customer, $this->product, '+233244123456');

    expect($a->reference)->toStartWith('SDG-')
        ->and($a->reference)->not->toBe($b->reference);
});
