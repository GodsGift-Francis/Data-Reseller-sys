<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Jobs\RetryRefundJob;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\RefundService;
use App\Services\SettingsService;
use App\Services\SmsService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Sprint 2 Paystack test-drill findings: a refund Paystack accepts is only
 * pending at the processor. Only refund.processed (webhook or poll) may mark
 * the order refunded; refund.failed must re-enter the retry sweep with an
 * owner alert instead of stranding the customer.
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

    $this->sentSms = [];
    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('send')->andReturnUsing(function ($to, $message) {
        $this->sentSms[] = [$to, $message];

        return true;
    })->byDefault();
    $this->app->instance(SmsService::class, $sms);
});

function refundWebhook($test, string $event, array $data)
{
    $body = json_encode(['event' => $event, 'data' => $data]);

    return $test->call('POST', '/webhooks/paystack', [], [], [], [
        'HTTP_X-PAYSTACK-SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_secret'),
        'CONTENT_TYPE' => 'application/json',
    ], $body);
}

it('keeps an accepted refund pending until refund.processed lands it', function () {
    Http::fake(['api.paystack.co/refund' => Http::response([
        'status' => true,
        'data' => ['id' => 19856663, 'status' => 'pending', 'reference' => 'DTR-RFD-1-1'],
    ], 200)]);

    app(RefundService::class)->refund($this->order, 'Delivery failed.');

    $order = $this->order->fresh();

    /* Accept is not landed: no refunded_at, lifetime value untouched, but
       already out of revenue while the money is in flight. */
    expect($order->status)->toBe(OrderStatus::RefundPending)
        ->and($order->refunded_at)->toBeNull()
        ->and($order->refund_status)->toBe('pending')
        ->and($order->refund_provider_id)->toBe('19856663')
        ->and($order->refund_provider_reference)->toBe('DTR-RFD-'.$order->id.'-1')
        ->and($order->refund_requested_at)->not->toBeNull()
        ->and($this->customer->fresh()->lifetime_value_pesewas)->toBe(500)
        ->and(Order::revenueBearing()->count())->toBe(0);

    /* A second refund() while one is in flight must not create another. */
    app(RefundService::class)->refund($order, 'Again');
    Http::assertSentCount(1);

    refundWebhook($this, 'refund.processed', [
        'status' => 'processed',
        'transaction_reference' => 'PS-123',
        'refund_reference' => $order->refund_provider_reference,
        'amount' => '500',
        'currency' => 'GHS',
    ])->assertOk()->assertSee('OK');

    $order = $this->order->fresh();

    expect($order->status)->toBe(OrderStatus::Refunded)
        ->and($order->refund_status)->toBe('processed')
        ->and($order->refunded_at)->not->toBeNull()
        ->and($order->refund_reference)->toBe('19856663')
        ->and($this->customer->fresh()->lifetime_value_pesewas)->toBe(0)
        ->and($this->customer->fresh()->orders_count)->toBe(0);

    /* Duplicate processed webhook: no second decrement, no second SMS. */
    $smsCount = count($this->sentSms);

    refundWebhook($this, 'refund.processed', [
        'status' => 'processed',
        'transaction_reference' => 'PS-123',
        'refund_reference' => $order->refund_provider_reference,
        'amount' => '500',
        'currency' => 'GHS',
    ])->assertOk()->assertSee('Already processed');

    expect($this->customer->fresh()->lifetime_value_pesewas)->toBe(0)
        ->and(count($this->sentSms))->toBe($smsCount);
});

it('requeues and alerts the owner when a pending refund later fails, then lands on retry', function () {
    Queue::fake();
    app(SettingsService::class)->set('alerts.phone', '+233200000000', 'alerts');

    $calls = 0;
    Http::fake([
        'api.paystack.co/refund' => function () use (&$calls) {
            $calls++;

            return $calls === 1
                ? Http::response(['data' => ['id' => 111, 'status' => 'pending']], 200)
                : Http::response(['data' => ['id' => 222, 'status' => 'processed']], 200);
        },
    ]);

    app(RefundService::class)->refund($this->order, 'Delivery failed.');
    $order = $this->order->fresh();
    expect($order->status)->toBe(OrderStatus::RefundPending);

    refundWebhook($this, 'refund.failed', [
        'status' => 'failed',
        'transaction_reference' => 'PS-123',
        'refund_reference' => $order->refund_provider_reference,
        'amount' => '500',
        'currency' => 'GHS',
    ])->assertOk()->assertSee('OK');

    $order = $this->order->fresh();

    expect($order->status)->toBe(OrderStatus::Failed)
        ->and($order->refund_status)->toBe('failed')
        ->and($order->refunded_at)->toBeNull()
        ->and($order->refund_failure_reason)->not->toBeNull()
        ->and(collect($this->sentSms)->pluck(0)->all())->toContain('+233200000000');

    Queue::assertPushed(RetryRefundJob::class, 1);

    /* Duplicate failure webhook must not requeue or re-alert. */
    refundWebhook($this, 'refund.failed', [
        'status' => 'failed',
        'transaction_reference' => 'PS-123',
        'refund_reference' => $order->refund_provider_reference,
        'amount' => '500',
        'currency' => 'GHS',
    ])->assertOk()->assertSee('Already processed');

    Queue::assertPushed(RetryRefundJob::class, 1);

    /* The requeued retry runs and this time the refund processes. */
    (new RetryRefundJob($order->id))->handle(
        app(RefundService::class),
        app(SettingsService::class),
        app(SmsService::class),
    );

    $order = $this->order->fresh();

    expect($order->status)->toBe(OrderStatus::Refunded)
        ->and($order->refund_provider_id)->toBe('222')
        ->and($this->customer->fresh()->lifetime_value_pesewas)->toBe(0);
});

it('polls pending refunds in the sweep when no webhook arrives', function () {
    Http::fake([
        'api.paystack.co/refund/*' => Http::response(['data' => ['id' => 333, 'status' => 'processed']], 200),
        'api.paystack.co/refund' => Http::response(['data' => ['id' => 333, 'status' => 'processing']], 200),
    ]);

    app(RefundService::class)->refund($this->order, 'Delivery failed.');
    expect($this->order->fresh()->status)->toBe(OrderStatus::RefundPending);

    /* Not due for a poll yet: sweep reports it pending, exit clean. */
    $this->artisan('refunds:retry')->assertExitCode(0);
    expect($this->order->fresh()->status)->toBe(OrderStatus::RefundPending);

    $this->order->update(['refund_checked_at' => now()->subMinutes(20)]);

    $this->artisan('refunds:retry')->assertExitCode(0);

    expect($this->order->fresh()->status)->toBe(OrderStatus::Refunded)
        ->and($this->customer->fresh()->lifetime_value_pesewas)->toBe(0);
});

it('requeues when the poll finds the refund failed', function () {
    Queue::fake();
    Http::fake([
        'api.paystack.co/refund/*' => Http::response(['data' => ['id' => 444, 'status' => 'failed']], 200),
        'api.paystack.co/refund' => Http::response(['data' => ['id' => 444, 'status' => 'pending']], 200),
    ]);

    app(RefundService::class)->refund($this->order, 'Delivery failed.');
    $this->order->update(['refund_checked_at' => now()->subMinutes(20)]);

    /* Poll flips it back to retryable; backoff means this sweep cannot
       finish it, so the exit code stays non-zero. */
    $this->artisan('refunds:retry')->assertExitCode(1);

    expect($this->order->fresh()->status)->toBe(OrderStatus::Failed)
        ->and($this->order->fresh()->refund_status)->toBe('failed');

    Queue::assertPushed(RetryRefundJob::class, 1);
});

it('surfaces pending refunds in health and reconcile, stale ones degrade both', function () {
    Http::fake([
        'api.paystack.co/transaction*' => Http::response(['data' => [], 'meta' => ['pageCount' => 1]], 200),
        'api.paystack.co/refund' => Http::response(['data' => ['id' => 555, 'status' => 'pending']], 200),
    ]);

    app(RefundService::class)->refund($this->order, 'Delivery failed.');

    $this->getJson('/health')->assertOk()
        ->assertJsonPath('checks.refund_pending_orders', 1)
        ->assertJsonPath('checks.stale_refund_pending_orders', 0);

    $this->artisan('reconcile')->assertExitCode(0);

    $this->order->update(['refund_requested_at' => now()->subHours(100)]);

    $this->getJson('/health')->assertStatus(503)
        ->assertJsonPath('checks.stale_refund_pending_orders', 1);

    $this->artisan('reconcile')->assertExitCode(1);
});

it('maps Ghana MoMo providers to Paystack codes mtn, vod and atl', function (string $network, string $expected) {
    $sent = null;
    Http::fake(function (Request $request) use (&$sent) {
        $sent = $request->data();

        return Http::response(['data' => ['status' => 'pay_offline', 'reference' => 'PS-123']], 200);
    });

    $result = app(PaymentService::class)->chargeMobileMoney($this->order, '+233244123456', $network);

    expect($sent['mobile_money']['provider'])->toBe($expected)
        ->and($result['display_text'])->toContain('Check your phone');
})->with([
    ['mtn', 'mtn'],
    ['telecel', 'vod'],
    ['vodafone', 'vod'],
    ['airteltigo', 'atl'],
    ['at', 'atl'],
    ['tgo', 'atl'],
]);

it('does not tell an immediately-successful MoMo payer to approve a prompt', function () {
    Http::fake(['api.paystack.co/charge' => Http::response([
        'data' => ['status' => 'success', 'reference' => 'PS-123'],
    ], 200)]);

    $result = app(PaymentService::class)->chargeMobileMoney($this->order, '+233244123456', 'mtn');

    expect($result['status'])->toBe('success')
        ->and($result['display_text'])->toBe('Payment successful.');
});
