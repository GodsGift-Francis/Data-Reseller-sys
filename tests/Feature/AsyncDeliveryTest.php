<?php

declare(strict_types=1);

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryException;
use App\Jobs\DeliverBundleJob;
use App\Jobs\PollDeliveryStatusJob;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\DeliveryResolutionService;
use App\Services\MsisdnService;
use App\Services\OrderService;
use App\Services\Providers\FailoverDataProvider;
use App\Services\Providers\HttpDataProvider;
use App\Services\Providers\MockDataProvider;
use App\Services\SettingsService;
use App\Services\SmsService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Sprint 1 async delivery. Providers accept first and confirm later; these
 * tests pin the money-critical rules: accepted is never retried or failed
 * over, empty float fails over, bad orders do not, and webhook/poll races
 * resolve exactly once.
 */
beforeEach(function () {
    config()->set('services.paystack.secret', 'sk_test_secret');

    $network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);

    $this->product = Product::create([
        'network_id' => $network->id,
        'sku' => 'MTN-1GB-NX',
        'provider_code' => '1',
        'name' => 'MTN 1GB',
        'volume_mb' => 1000,
        'validity_days' => 0,
        'base_price_pesewas' => 400,
        'selling_price_pesewas' => 500,
    ]);

    $this->customer = Customer::create(['msisdn' => '+233244123456']);
    $this->order = app(OrderService::class)->place($this->customer, $this->product, '+233244123456');
    app(OrderService::class)->markPaid($this->order, 'PS-123');
    $this->order->refresh()->load('product.network', 'customer');

    $this->sms = Mockery::mock(SmsService::class);
    $this->sms->shouldReceive('send')->andReturnTrue()->byDefault();
    $this->app->instance(SmsService::class, $this->sms);
});

function configureHttpProvider(string $prefix, array $overrides = []): HttpDataProvider
{
    $settings = app(SettingsService::class);

    foreach (array_merge([
        'endpoint' => 'https://primary.example/purchase',
        'auth_type' => 'api_key',
        'auth_header' => 'X-API-Key',
        'auth_token' => 'test-key',
        'field_msisdn' => 'recipient',
        'field_bundle' => 'capacity',
        'field_network' => 'networkKey',
        'network_map' => '{"mtn":"YELLO","telecel":"TELECEL","airteltigo":"AT_PREMIUM"}',
        'send_amount' => false,
        'field_reference' => 'clientReference',
        'status_path' => 'data.status',
        'reference_path' => 'data.reference',
    ], $overrides) as $key => $value) {
        $settings->set($prefix.'.'.$key, $value, 'delivery');
    }

    return new HttpDataProvider($settings, app(MsisdnService::class), $prefix);
}

it('maps networkKey from settings and omits amount when send_amount is off', function () {
    $provider = configureHttpProvider('delivery');

    $request = $provider->buildRequest($this->order);

    expect($request['payload'])->toBe([
        'recipient' => '0244123456',
        'capacity' => '1',
        'networkKey' => 'YELLO',
        'clientReference' => $this->order->reference,
    ]);
});

it('prefers the per-product provider_network and can send cost as amount', function () {
    $this->product->update(['provider_network' => 'AT_BIGTIME']);
    $this->order->refresh()->load('product.network', 'customer');

    $provider = configureHttpProvider('delivery', [
        'send_amount' => true,
        'field_amount' => 'amount',
        'amount_source' => 'cost',
        'amount_unit' => 'cedis',
    ]);

    $payload = $provider->buildRequest($this->order)['payload'];

    expect($payload['networkKey'])->toBe('AT_BIGTIME')
        ->and($payload['amount'])->toEqual(4);
});

it('treats a PROCESSING accept as processing, never delivered or failed', function () {
    Http::fake([
        'primary.example/*' => Http::response([
            'success' => true,
            'data' => ['status' => 'PROCESSING', 'reference' => 'DH-1'],
        ]),
    ]);

    $result = configureHttpProvider('delivery')->deliver($this->order);

    expect($result['state'])->toBe(DeliveryState::Processing)
        ->and($result['success'])->toBeFalse()
        ->and($result['reference'])->toBe('DH-1')
        ->and($result['provider'])->toBe('delivery');
});

it('treats an unknown status as processing, not a guess either way', function () {
    Http::fake([
        'primary.example/*' => Http::response(['data' => ['status' => 'SOMETHING_NEW', 'reference' => 'DH-2']]),
    ]);

    expect(configureHttpProvider('delivery')->deliver($this->order)['state'])
        ->toBe(DeliveryState::Processing);
});

it('never fails over an accepted processing order', function () {
    $secondaryCalls = 0;

    Http::fake([
        'primary.example/*' => Http::response(['data' => ['status' => 'PROCESSING', 'reference' => 'DH-3']]),
        'secondary.example/*' => function () use (&$secondaryCalls) {
            $secondaryCalls++;

            return Http::response(['data' => ['status' => 'completed', 'reference' => 'HC-1']]);
        },
    ]);

    $failover = new FailoverDataProvider([
        configureHttpProvider('delivery'),
        configureHttpProvider('delivery.secondary', ['endpoint' => 'https://secondary.example/purchase']),
    ]);

    $result = $failover->deliver($this->order);

    expect($result['state'])->toBe(DeliveryState::Processing)
        ->and($secondaryCalls)->toBe(0);
});

it('fails over on empty float (402) to the secondary', function () {
    Http::fake([
        'primary.example/*' => Http::response(['message' => 'Insufficient balance'], 402),
        'secondary.example/*' => Http::response(['data' => ['status' => 'completed', 'reference' => 'HC-2']]),
    ]);

    $failover = new FailoverDataProvider([
        configureHttpProvider('delivery'),
        configureHttpProvider('delivery.secondary', ['endpoint' => 'https://secondary.example/purchase']),
    ]);

    $result = $failover->deliver($this->order);

    expect($result['state'])->toBe(DeliveryState::Delivered)
        ->and($result['provider'])->toBe('delivery.secondary')
        ->and($result['reference'])->toBe('HC-2');
});

it('fails over when a 400 body says the wallet is empty', function () {
    Http::fake([
        'primary.example/*' => Http::response(['message' => 'Wallet balance insufficient for this purchase'], 400),
        'secondary.example/*' => Http::response(['data' => ['status' => 'delivered', 'reference' => 'HC-3']]),
    ]);

    $failover = new FailoverDataProvider([
        configureHttpProvider('delivery'),
        configureHttpProvider('delivery.secondary', ['endpoint' => 'https://secondary.example/purchase']),
    ]);

    expect($failover->deliver($this->order)['state'])->toBe(DeliveryState::Delivered);
});

it('does not fail over a genuinely bad order', function () {
    $secondaryCalls = 0;

    Http::fake([
        'primary.example/*' => Http::response(['message' => 'Invalid recipient number'], 422),
        'secondary.example/*' => function () use (&$secondaryCalls) {
            $secondaryCalls++;

            return Http::response(['data' => ['status' => 'delivered']]);
        },
    ]);

    $failover = new FailoverDataProvider([
        configureHttpProvider('delivery'),
        configureHttpProvider('delivery.secondary', ['endpoint' => 'https://secondary.example/purchase']),
    ]);

    expect(fn () => $failover->deliver($this->order))
        ->toThrow(DeliveryException::class);

    expect($secondaryCalls)->toBe(0);
});

it('accepts into processing, queues the poller, then poll confirms delivered once', function () {
    Queue::fake();
    app(SettingsService::class)->set('delivery.mock_outcome', 'processing_then_success', 'delivery');

    (new DeliverBundleJob($this->order->id))->handle(
        app(MockDataProvider::class),
        app(OrderService::class),
        app(DeliveryResolutionService::class),
        app(SettingsService::class),
    );

    $order = $this->order->fresh();

    expect($order->status)->toBe(OrderStatus::Processing)
        ->and($order->delivery_provider)->toBe('mock')
        ->and($order->delivery_accepted_at)->not->toBeNull()
        ->and($order->delivered_at)->toBeNull();

    Queue::assertPushed(PollDeliveryStatusJob::class);

    $this->sms->shouldReceive('send')->once()->andReturnTrue();

    (new PollDeliveryStatusJob($this->order->id))->handle(
        app(MockDataProvider::class),
        app(DeliveryResolutionService::class),
        app(SettingsService::class),
    );

    expect($this->order->fresh()->status)->toBe(OrderStatus::Delivered)
        ->and($this->order->fresh()->delivered_at)->not->toBeNull();
});

it('refunds when confirmation never arrives before the poll timeout', function () {
    Http::fake(['api.paystack.co/refund' => Http::response(['data' => ['id' => 777, 'status' => 'processed']], 200)]);
    app(SettingsService::class)->set('delivery.mock_outcome', 'processing_forever', 'delivery');
    app(SettingsService::class)->set('delivery.poll_timeout_minutes', 90, 'delivery');

    $this->order->update([
        'status' => OrderStatus::Processing,
        'delivery_provider' => 'mock',
        'provider_reference' => 'MOCK-1',
        'delivery_accepted_at' => now()->subMinutes(91),
    ]);

    (new PollDeliveryStatusJob($this->order->id))->handle(
        app(MockDataProvider::class),
        app(DeliveryResolutionService::class),
        app(SettingsService::class),
    );

    $order = $this->order->fresh();

    expect($order->status)->toBe(OrderStatus::Refunded)
        ->and($order->refund_reference)->toBe('777');
});

it('polls the status endpoint of the provider that accepted the order', function () {
    Http::fake([
        'secondary.example/status*' => Http::response(['data' => ['status' => 'completed', 'reference' => 'HC-9']]),
    ]);

    $failover = new FailoverDataProvider([
        configureHttpProvider('delivery', ['status_endpoint' => 'https://primary.example/status']),
        configureHttpProvider('delivery.secondary', [
            'endpoint' => 'https://secondary.example/purchase',
            'status_endpoint' => 'https://secondary.example/status',
        ]),
    ]);

    $this->order->update([
        'status' => OrderStatus::Processing,
        'delivery_provider' => 'delivery.secondary',
        'provider_reference' => 'HC-9',
        'delivery_accepted_at' => now(),
    ]);
    $this->order->refresh()->load('product.network', 'customer');

    (new PollDeliveryStatusJob($this->order->id))->handle(
        $failover,
        app(DeliveryResolutionService::class),
        app(SettingsService::class),
    );

    expect($this->order->fresh()->status)->toBe(OrderStatus::Delivered);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'secondary.example/status')
        && str_contains($request->url(), 'reference=HC-9'));
});

it('resolves a signed delivery webhook exactly once across duplicates and a late poll', function () {
    app(SettingsService::class)->set('delivery.webhook_secret', 'whsec_test', 'delivery');
    app(SettingsService::class)->set('delivery.webhook_status_path', 'data.status', 'delivery');

    $this->order->update([
        'status' => OrderStatus::Processing,
        'delivery_provider' => 'delivery',
        'provider_reference' => 'DH-10',
        'delivery_accepted_at' => now(),
    ]);

    $payload = json_encode([
        'reference' => $this->order->reference,
        'data' => ['status' => 'delivered', 'reference' => 'DH-10'],
    ]);
    $signature = hash_hmac('sha256', $payload, 'whsec_test');

    $this->sms->shouldReceive('send')->once()->andReturnTrue();

    foreach ([1, 2] as $attempt) {
        $this->call('POST', '/webhooks/delivery/primary', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIGNATURE' => $signature,
        ], $payload)->assertOk();
    }

    expect($this->order->fresh()->status)->toBe(OrderStatus::Delivered);

    /* A poll landing after the webhook is a no-op, not a second resolution. */
    app(SettingsService::class)->set('delivery.mock_outcome', 'processing_then_success', 'delivery');
    (new PollDeliveryStatusJob($this->order->id))->handle(
        app(MockDataProvider::class),
        app(DeliveryResolutionService::class),
        app(SettingsService::class),
    );

    expect($this->order->fresh()->status)->toBe(OrderStatus::Delivered);
});

it('rejects unsigned and badly signed delivery webhooks without resolving', function () {
    $this->order->update([
        'status' => OrderStatus::Processing,
        'delivery_provider' => 'delivery',
        'provider_reference' => 'DH-11',
        'delivery_accepted_at' => now(),
    ]);

    $payload = json_encode([
        'reference' => $this->order->reference,
        'data' => ['status' => 'delivered', 'reference' => 'DH-11'],
    ]);

    /* No secret configured: endpoint refuses outright. */
    $this->call('POST', '/webhooks/delivery/primary', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
    ], $payload)->assertStatus(503);

    app(SettingsService::class)->set('delivery.webhook_secret', 'whsec_test', 'delivery');

    $this->call('POST', '/webhooks/delivery/primary', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SIGNATURE' => 'deadbeef',
    ], $payload)->assertStatus(401);

    expect($this->order->fresh()->status)->toBe(OrderStatus::Processing);
});

it('refunds once on a signed failure webhook, duplicates included', function () {
    Http::fake(['api.paystack.co/refund' => Http::response(['data' => ['id' => 888, 'status' => 'processed']], 200)]);
    app(SettingsService::class)->set('delivery.webhook_secret', 'whsec_test', 'delivery');
    app(SettingsService::class)->set('delivery.webhook_status_path', 'data.status', 'delivery');

    $this->order->update([
        'status' => OrderStatus::Processing,
        'delivery_provider' => 'delivery',
        'provider_reference' => 'DH-12',
        'delivery_accepted_at' => now(),
    ]);

    $payload = json_encode([
        'reference' => $this->order->reference,
        'data' => ['status' => 'failed', 'reference' => 'DH-12'],
    ]);
    $signature = 'sha256='.hash_hmac('sha256', $payload, 'whsec_test');

    foreach ([1, 2] as $attempt) {
        $this->call('POST', '/webhooks/delivery/primary', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIGNATURE' => $signature,
        ], $payload)->assertOk();
    }

    expect($this->order->fresh()->status)->toBe(OrderStatus::Refunded);

    Http::assertSentCount(1);
});

it('does not fail over an ambiguous soft failure', function () {
    $counter = new stdClass;
    $counter->calls = 0;

    $ambiguous = new class implements DataProvider
    {
        public function deliver(Order $order): array
        {
            return ['state' => DeliveryState::Failed, 'success' => false, 'reference' => null, 'message' => 'no', 'provider' => 'primary', 'permanent' => false, 'failoverable' => false];
        }

        public function checkStatus(Order $order): array
        {
            return $this->deliver($order);
        }

        public function key(): string
        {
            return 'primary';
        }

        public function name(): string
        {
            return 'primary';
        }
    };

    $secondary = new class($counter) implements DataProvider
    {
        public function __construct(private stdClass $counter) {}

        public function deliver(Order $order): array
        {
            $this->counter->calls++;

            return ['state' => DeliveryState::Delivered, 'success' => true, 'reference' => 'x', 'message' => null, 'provider' => 'secondary', 'permanent' => false, 'failoverable' => false];
        }

        public function checkStatus(Order $order): array
        {
            return $this->deliver($order);
        }

        public function key(): string
        {
            return 'secondary';
        }

        public function name(): string
        {
            return 'secondary';
        }
    };

    $result = (new FailoverDataProvider([$ambiguous, $secondary]))->deliver(new Order);

    expect($result['state'])->toBe(DeliveryState::Failed)
        ->and($counter->calls)->toBe(0);
});
