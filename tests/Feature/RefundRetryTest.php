<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Jobs\RetryRefundJob;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\DeliveryResolutionService;
use App\Services\OrderService;
use App\Services\ProviderBalanceService;
use App\Services\RefundService;
use App\Services\SettingsService;
use App\Services\SmsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Sprint 2+4 rehearsal findings F1-F4/F6: a refund Paystack cannot take must
 * be retried until it lands, unreachable endpoints must fail safe instead of
 * crashing, and drills must report failure honestly.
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
    $this->order->update([
        'status' => OrderStatus::Failed,
        'failure_reason' => 'Provider rejected the order.',
    ]);
    $this->order->refresh()->load('product', 'customer');

    $this->sms = Mockery::mock(SmsService::class);
    $this->sms->shouldReceive('send')->andReturnTrue()->byDefault();
    $this->app->instance(SmsService::class, $this->sms);
});

it('retries a failed refund on the sweep until it lands, exactly once', function () {
    $calls = 0;

    Http::fake([
        'api.paystack.co/refund' => function () use (&$calls) {
            $calls++;

            return $calls === 1
                ? Http::response(['message' => 'boom'], 500)
                : Http::response(['data' => ['id' => 4242, 'status' => 'processed']], 200);
        },
    ]);

    /* First attempt fails: order stays failed + unrefunded, attempt counted. */
    expect(fn () => app(RefundService::class)->refund($this->order, 'Delivery failed.'))
        ->toThrow(RuntimeException::class);

    $order = $this->order->fresh();

    expect($order->status)->toBe(OrderStatus::Failed)
        ->and($order->refunded_at)->toBeNull()
        ->and($order->refund_attempts)->toBe(1);

    /* Not yet due: sweep leaves it alone and reports outstanding. */
    $this->artisan('refunds:retry')->assertExitCode(1);
    expect($calls)->toBe(1);

    /* Backoff elapsed: sweep retries and the money lands. */
    $this->order->update(['refund_last_attempt_at' => now()->subMinutes(10)]);

    $this->artisan('refunds:retry')->assertExitCode(0);

    $order = $this->order->fresh();

    expect($order->status)->toBe(OrderStatus::Refunded)
        ->and($order->refund_reference)->toBe('4242')
        ->and($order->refund_attempts)->toBe(2)
        ->and($this->customer->fresh()->lifetime_value_pesewas)->toBe(0);

    /* Idempotent: further sweeps do nothing. */
    $this->artisan('refunds:retry')->assertExitCode(0);
    expect($calls)->toBe(2);
});

it('texts the customer once and alerts the owner after repeated refund failures', function () {
    Http::fake(['api.paystack.co/refund' => Http::response(['message' => 'nope'], 500)]);
    app(SettingsService::class)->set('alerts.phone', '+233200000000', 'alerts');

    $this->order->update(['refund_attempts' => 4, 'refund_last_attempt_at' => now()->subHour()]);

    $sentTo = [];
    $this->sms->shouldReceive('send')
        ->andReturnUsing(function ($to, $message) use (&$sentTo) {
            $sentTo[] = [$to, $message];

            return true;
        });

    (new RetryRefundJob($this->order->id))->handle(
        app(RefundService::class),
        app(SettingsService::class),
        app(SmsService::class),
    );

    $order = $this->order->fresh();

    expect($order->refund_attempts)->toBe(5)
        ->and($order->refund_delay_notified_at)->not->toBeNull()
        ->and($order->refund_alerted_at)->not->toBeNull()
        ->and(collect($sentTo)->pluck(0)->all())->toContain('+233244123456', '+233200000000');
});

it('queues a refund retry when the immediate refund fails in resolution', function () {
    Queue::fake();
    Http::fake(['api.paystack.co/refund' => Http::response(['message' => 'down'], 503)]);

    app(DeliveryResolutionService::class)->refundQuietly($this->order, 'Delivery failed.');

    Queue::assertPushed(RetryRefundJob::class);
});

it('provider balance returns null instead of crashing when unreachable', function () {
    app(SettingsService::class)->set('delivery.balance_endpoint', 'https://unreachable.example/balance', 'delivery');
    Http::fake(fn () => throw new ConnectionException('Connection refused'));

    expect(app(ProviderBalanceService::class)->balancePesewas())->toBeNull();

    $this->artisan('provider:balance')->assertExitCode(0);
});

it('reconcile fails cleanly instead of crashing when Paystack is unreachable', function () {
    Http::fake(fn () => throw new ConnectionException('Connection timed out'));

    $this->artisan('reconcile')->assertExitCode(1);
});

it('paystack simulate exits non-zero when the drill is not accepted', function () {
    $pending = app(OrderService::class)->place($this->customer, $this->product, '+233244123456');

    Http::fake(['*webhooks/paystack' => Http::response('Amount mismatch', 200)]);

    $this->artisan('paystack:simulate', ['reference' => $pending->reference, '--amount' => 100])
        ->assertExitCode(1);
});

it('paystack simulate exits zero only on an OK drill', function () {
    $pending = app(OrderService::class)->place($this->customer, $this->product, '+233244123456');
    $pending->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);

    Http::fake(['*webhooks/paystack' => Http::response('OK', 200)]);

    $this->artisan('paystack:simulate', ['reference' => $pending->reference])
        ->assertExitCode(0);
});
