<?php

namespace Tests\Feature;

use App\Contracts\DataProvider;
use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Exceptions\DeliveryException;
use App\Jobs\DeliverBundleJob;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\DeliverySubmissionService;
use App\Services\OrderService;
use App\Services\Providers\FailoverDataProvider;
use App\Services\Providers\HttpDataProvider;
use App\Services\RefundService;
use App\Services\SettingsService;
use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider as Cases;
use Tests\TestCase;

class DeliverySubmissionTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);
        $product = Product::create(['network_id' => $network->id, 'sku' => 'TEST', 'name' => '1 GB',
            'provider_code' => 'P1', 'volume_mb' => 1000, 'base_price_pesewas' => 400, 'selling_price_pesewas' => 550]);
        $this->enableDataSiteBuilderTestMode($product);
        $customer = Customer::create(['msisdn' => '+233244123456']);
        $this->order = app(OrderService::class)->place($customer, $product, $customer->msisdn);
        app(OrderService::class)->markPaid($this->order, 'PS-TEST');
    }

    private function provider(\Closure $action, string $name = 'fixture'): DataProvider
    {
        return new class($action, $name) implements DataProvider
        {
            public function __construct(private \Closure $action, private string $providerName) {}

            public function deliver(Order $order): array
            {
                return ($this->action)($order);
            }

            public function name(): string
            {
                return $this->providerName;
            }
        };
    }

    public static function unresolved(): array
    {
        return [
            'accepted' => [['state' => 'accepted', 'success' => true, 'reference' => 'UP1', 'message' => null], DeliveryState::Accepted],
            'unknown' => [['state' => 'unknown', 'success' => false, 'reference' => null, 'message' => null], DeliveryState::Unknown],
            'legacy success' => [['success' => true, 'reference' => 'UP1', 'message' => null], DeliveryState::Unknown],
        ];
    }

    #[Cases('unresolved')]
    public function test_unresolved_outcomes_are_not_delivered_retried_or_refunded(array $result, DeliveryState $state): void
    {
        $calls = 0;
        $provider = $this->provider(function () use (&$calls, $result) {
            $calls++;

            return $result;
        });
        $service = app(DeliverySubmissionService::class);
        $this->assertSame($state, $service->submit($this->order->id, $provider));
        $this->assertNull($service->submit($this->order->id, $provider));
        $fresh = $this->order->fresh();
        $this->assertSame(1, $calls);
        $this->assertSame(1, $fresh->delivery_attempts);
        $this->assertSame(OrderStatus::Processing, $fresh->status);
        $this->assertNull($fresh->delivered_at);
        $this->assertFalse($fresh->canRetryDelivery());
        $this->assertFalse($fresh->canRefund());
        (new DeliverBundleJob($fresh->id))->failed(new \RuntimeException('Worker interrupted'));
        $this->assertSame(OrderStatus::Processing, $fresh->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_overlapping_submission_loses_atomic_claim(): void
    {
        $service = app(DeliverySubmissionService::class);
        $second = $this->provider(function () {
            $this->fail('Duplicate provider call');
        });
        $first = $this->provider(function () use ($service, $second) {
            $this->assertNull($service->submit($this->order->id, $second));

            return ['state' => 'delivered', 'success' => true, 'reference' => 'D1', 'message' => null];
        });
        $this->assertSame(DeliveryState::Delivered, $service->submit($this->order->id, $first));
        $this->assertNotNull($this->order->fresh()->delivered_at);
        $this->assertSame('D1', $this->order->fresh()->provider_reference);
    }

    public function test_connection_exception_is_unknown_not_safe_to_retry(): void
    {
        $provider = $this->provider(fn () => throw new ConnectionException('Timed out after sending'));
        $this->assertSame(DeliveryState::Unknown, app(DeliverySubmissionService::class)->submit($this->order->id, $provider));
        $this->assertSame(OrderStatus::Processing, $this->order->fresh()->status);
    }

    public function test_only_explicit_non_acceptance_allows_retry(): void
    {
        $provider = $this->provider(fn () => throw new DeliveryException('Not accepted', safeToRetry: true));
        $service = app(DeliverySubmissionService::class);
        $this->assertSame(DeliveryState::Retryable, $service->submit($this->order->id, $provider));
        $this->assertTrue($this->order->fresh()->canRetryDelivery());
        $delivered = $this->provider(fn () => ['state' => 'delivered', 'success' => true, 'reference' => 'D2', 'message' => null]);
        $this->assertSame(DeliveryState::Delivered, $service->submit($this->order->id, $delivered));
        $this->assertSame(2, $this->order->fresh()->delivery_attempts);
    }

    public function test_failover_does_not_submit_again_after_an_unknown_exception(): void
    {
        $uncertain = $this->provider(fn () => throw new DeliveryException('Unknown outcome'), 'primary');
        $secondary = $this->provider(function () {
            $this->fail('Unsafe failover');
        });
        $result = (new FailoverDataProvider([$uncertain, $secondary]))->deliver($this->order);
        $this->assertSame('unknown', $result['state']);
        $this->assertSame('primary', $result['provider']);
    }

    public function test_generic_http_uses_cost_and_preserves_pending_reference(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('delivery.endpoint', 'https://supplier.test/orders', 'delivery');
        Http::fake(['supplier.test/*' => Http::response(['status' => 'success', 'reference' => 'UPSTREAM1'])]);
        $this->assertSame(DeliveryState::Accepted, app(DeliverySubmissionService::class)->submit($this->order->id, app(HttpDataProvider::class)));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['amount'] === 400 && $request['reference'] === $this->order->reference);
        $this->assertSame('UPSTREAM1', $this->order->fresh()->provider_reference);
        $this->assertNull($this->order->fresh()->delivered_at);
    }

    public function test_http_error_is_not_automatically_retried(): void
    {
        app(SettingsService::class)->set('delivery.endpoint', 'https://supplier.test/orders', 'delivery');
        Http::fake(['supplier.test/*' => Http::response([], 503)]);
        $this->assertSame(DeliveryState::Unknown, app(DeliverySubmissionService::class)->submit($this->order->id, app(HttpDataProvider::class)));
        Http::assertSentCount(1);
    }

    public function test_manual_refund_cannot_override_an_unresolved_submission(): void
    {
        $stale = $this->order;
        app(DeliverySubmissionService::class)->submit($stale->id, $this->provider(fn () => [
            'state' => 'accepted', 'success' => false, 'reference' => 'A1', 'message' => null,
        ]));
        try {
            app(RefundService::class)->refund($stale, 'Owner tried refund');
            $this->fail('Unresolved order refunded');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unresolved', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_confirmed_rejection_refunds_once_without_resubmitting(): void
    {
        config(['services.paystack.secret' => 'sk_test_local']);
        $sms = $this->mock(SmsService::class, fn ($mock) => $mock->shouldReceive('send')->once()->andReturnTrue());
        Http::fake(['api.paystack.co/refund' => Http::response(['data' => ['id' => 99]])]);
        $calls = 0;
        $provider = $this->provider(function () use (&$calls) {
            $calls++;

            return ['state' => 'rejected', 'success' => false, 'reference' => null, 'message' => 'Not accepted'];
        });
        $job = new DeliverBundleJob($this->order->id);
        $job->handle($provider, app(OrderService::class), app(RefundService::class), $sms);
        $job->handle($provider, app(OrderService::class), app(RefundService::class), $sms);
        $this->assertSame(1, $calls);
        $this->assertSame(OrderStatus::Refunded, $this->order->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_missing_supplier_cost_is_rejected_before_network_call(): void
    {
        $this->order->update(['base_price_pesewas' => 0]);
        app(SettingsService::class)->set('delivery.endpoint', 'https://supplier.test/orders', 'delivery');
        $this->assertSame(DeliveryState::Rejected, app(DeliverySubmissionService::class)->submit($this->order->id, app(HttpDataProvider::class)));
        Http::assertNothingSent();
    }

    public function test_owner_can_inspect_an_accepted_order(): void
    {
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $owner = \App\Models\User::factory()->create(['is_active' => true]);
        $owner->assignRole(\App\Enums\Role::SuperAdmin->value);
        app(DeliverySubmissionService::class)->submit($this->order->id, $this->provider(fn () => [
            'state' => 'accepted', 'success' => false, 'reference' => 'SUPPLIER-PENDING', 'message' => 'Awaiting supplier confirmation',
        ]));
        $this->actingAs($owner)->get('/admin/orders/'.$this->order->id)
            ->assertOk()->assertSee('SUPPLIER-PENDING')->assertSee('Awaiting supplier confirmation');
    }
}
