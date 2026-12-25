<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Jobs\DeliverBundleJob;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\OrderService;
use Illuminate\Support\Facades\Queue;

/**
 * Anyone on the internet can POST to the webhook URL. These tests are what stand
 * between that fact and someone giving themselves 50GB for free.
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
    $this->enableDataSiteBuilderTestMode($this->product, 'sk_test_secret');

    $this->customer = Customer::create(['msisdn' => '+233244123456']);

    $this->order = app(OrderService::class)->place($this->customer, $this->product, '+233244123456');

    Queue::fake();
});

function signed(array $payload): array
{
    $body = json_encode($payload);

    return [$body, ['x-paystack-signature' => hash_hmac('sha512', $body, 'sk_test_secret')]];
}

it('rejects a webhook with no signature', function () {
    $this->postJson('/webhooks/paystack', ['event' => 'charge.success'])
        ->assertStatus(401);

    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('rejects a forged signature', function () {
    $this->call('POST', '/webhooks/paystack', [], [], [], [
        'HTTP_X-PAYSTACK-SIGNATURE' => 'nonsense',
        'CONTENT_TYPE' => 'application/json',
    ], json_encode(['event' => 'charge.success', 'data' => ['reference' => $this->order->reference]]))
        ->assertStatus(401);

    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('refuses to deliver when the amount paid is less than the amount quoted', function () {
    [$body, $headers] = signed([
        'event' => 'charge.success',
        'data' => ['reference' => $this->order->reference, 'amount' => 100],   // GHS 1.00 for a GHS 5.50 bundle
    ]);

    $this->call('POST', '/webhooks/paystack', [], [], [], [
        'HTTP_X-PAYSTACK-SIGNATURE' => $headers['x-paystack-signature'],
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending);

    Queue::assertNotPushed(DeliverBundleJob::class);
});

it('marks paid and queues delivery on a valid charge', function () {
    [$body, $headers] = signed([
        'event' => 'charge.success',
        'data' => ['reference' => $this->order->reference, 'amount' => 550, 'status' => 'success', 'currency' => 'GHS'],
    ]);

    $this->call('POST', '/webhooks/paystack', [], [], [], [
        'HTTP_X-PAYSTACK-SIGNATURE' => $headers['x-paystack-signature'],
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($this->customer->fresh()->lifetime_value_pesewas)->toBe(550);

    Queue::assertPushed(DeliverBundleJob::class);
});

it('is idempotent when Paystack replays the same webhook', function () {
    [$body, $headers] = signed([
        'event' => 'charge.success',
        'data' => ['reference' => $this->order->reference, 'amount' => 550, 'status' => 'success', 'currency' => 'GHS'],
    ]);

    foreach (range(1, 3) as $ignored) {
        $this->call('POST', '/webhooks/paystack', [], [], [], [
            'HTTP_X-PAYSTACK-SIGNATURE' => $headers['x-paystack-signature'],
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();
    }

    /* Paid once, credited once, delivered once. */
    expect($this->customer->fresh()->orders_count)->toBe(1)
        ->and($this->customer->fresh()->lifetime_value_pesewas)->toBe(550);

    Queue::assertPushed(DeliverBundleJob::class, 1);
});

it('never loads a bundle onto a number on a different network', function () {
    Network::create(['code' => 'telecel', 'name' => 'Telecel', 'msisdn_prefixes' => ['20']]);

    expect(fn () => app(OrderService::class)->place($this->customer, $this->product, 'not-a-number'))
        ->toThrow(InvalidArgumentException::class);
});

it('credits a customer only once even if the callback and webhook both fire', function () {
    /* The webhook and the browser callback both call markPaid on the same pending
       order. Only the one that flips the row may credit, or lifetime value doubles. */
    $first = app(OrderService::class)->markPaid($this->order, 'PS-1');
    $second = app(OrderService::class)->markPaid($this->order->fresh(), 'PS-1');

    expect($first)->toBeTrue()
        ->and($second)->toBeFalse()
        ->and($this->customer->fresh()->lifetime_value_pesewas)->toBe(550)
        ->and($this->customer->fresh()->orders_count)->toBe(1);
});
