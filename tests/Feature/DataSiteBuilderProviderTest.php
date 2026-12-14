<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\DataSiteBuilderReconciliationService;
use App\Services\DeliverySubmissionService;
use App\Services\OrderService;
use App\Services\Providers\DataSiteBuilderApiClient;
use App\Services\Providers\DataSiteBuilderDataProvider;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DataSiteBuilderProviderTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private const SUPPLIER_BUNDLE_ID = '0123456789abcdef01234567';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        $network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);
        $product = Product::create([
            'network_id' => $network->id,
            'sku' => 'TEST-1GB',
            'name' => '1 GB',
            'provider_code' => self::SUPPLIER_BUNDLE_ID,
            'volume_mb' => 1000,
            'base_price_pesewas' => 400,
            'selling_price_pesewas' => 550,
        ]);
        $this->enableDataSiteBuilderTestMode($product);

        $customer = Customer::create(['msisdn' => '+233244123456']);
        $this->order = app(OrderService::class)->place($customer, $product, $customer->msisdn);
        app(OrderService::class)->markPaid($this->order, 'PS-DSB-TEST');
    }

    public function test_purchase_uses_the_catalogue_id_and_stable_reference_and_keeps_pending_unfulfilled(): void
    {
        $this->fakeCatalogueAndPurchase([
            'status' => 'success',
            'sandbox' => true,
            'data' => [
                'reference' => 'ORD_SUPPLIER_001',
                'client_reference' => $this->order->reference,
                'status' => 'pending',
                'amount' => 4.00,
            ],
        ]);

        $state = app(DeliverySubmissionService::class)->submit($this->order->id, app(DataSiteBuilderDataProvider::class));

        $this->assertSame(DeliveryState::Accepted, $state);
        $fresh = $this->order->fresh();
        $this->assertSame(OrderStatus::Processing, $fresh->status);
        $this->assertSame(DeliveryState::Accepted, $fresh->delivery_state);
        $this->assertSame('ORD_SUPPLIER_001', $fresh->provider_reference);
        $this->assertNull($fresh->delivered_at);
        Http::assertSentCount(2);
        $purchase = Http::recorded(fn ($request) => str_ends_with($request->url(), '/api/buy-data'))->first();
        $this->assertNotNull($purchase);
        $request = $purchase[0];
        $this->assertSame(self::SUPPLIER_BUNDLE_ID, $request['id']);
        $this->assertSame($this->order->reference, $request['ref']);
        $this->assertSame('0244123456', $request['phone']);
        $this->assertEquals(1024, $request['volumeInMB']);
        $this->assertSame('mtn', $request['networkType']);
        $this->assertTrue($request->hasHeader('X-API-KEY', 'rd_test_automated_fixture'));
    }

    public function test_http_error_cannot_be_misread_as_a_completed_purchase(): void
    {
        $this->fakeCatalogueAndPurchase([
            'status' => 'error',
            'sandbox' => true,
            'data' => ['reference' => 'ORD_UNCERTAIN', 'status' => 'completed', 'amount' => 4.00],
        ], 502);

        $state = app(DeliverySubmissionService::class)->submit($this->order->id, app(DataSiteBuilderDataProvider::class));

        $this->assertSame(DeliveryState::Unknown, $state);
        $this->assertSame(OrderStatus::Processing, $this->order->fresh()->status);
        $this->assertNull($this->order->fresh()->delivered_at);
    }

    public function test_timeout_is_not_retried_and_client_reference_reconciliation_can_finish_it(): void
    {
        $purchaseAttempts = 0;
        Http::fake(function ($request) use (&$purchaseAttempts) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/catalogue') {
                return Http::response($this->catalogueBody());
            }

            if ($path === '/api/buy-data') {
                $purchaseAttempts++;
                throw new ConnectionException('Timed out after request submission.');
            }

            if ($path === '/api/orders') {
                return Http::response([
                    'status' => 'success',
                    'data' => ['orders' => [[
                        'reference' => 'ORD_RECOVERED_001',
                        'client_reference' => $this->order->reference,
                        'status' => 'completed',
                        'message' => 'Bundle delivered.',
                    ]]],
                ]);
            }

            return Http::response(['status' => 'error'], 404);
        });

        $submission = app(DeliverySubmissionService::class);
        $provider = app(DataSiteBuilderDataProvider::class);
        $this->assertSame(DeliveryState::Unknown, $submission->submit($this->order->id, $provider));
        $this->assertNull($submission->submit($this->order->id, $provider));
        $this->assertSame(1, $this->order->fresh()->delivery_attempts);
        $this->assertSame(OrderStatus::Processing, $this->order->fresh()->status);
        $this->assertSame(1, $purchaseAttempts);
        Http::assertSentCount(1);

        $state = app(DataSiteBuilderReconciliationService::class)->reconcile($this->order->id);

        $this->assertSame(DeliveryState::Delivered, $state);
        $this->assertSame(OrderStatus::Delivered, $this->order->fresh()->status);
        $this->assertSame('ORD_RECOVERED_001', $this->order->fresh()->provider_reference);
        $this->assertSame(1, $purchaseAttempts);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => parse_url($request->url(), PHP_URL_PATH) === '/api/orders');
    }

    public function test_test_mode_does_not_use_a_live_key_for_purchases(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('datasitebuilder.test_api_key', '', 'datasitebuilder');
        $settings->set('datasitebuilder.live_api_key', 'rd_live_fixture', 'datasitebuilder');

        $this->assertFalse(app(DataSiteBuilderApiClient::class)->isConfigured());
        $this->assertSame(DeliveryState::Rejected, app(DeliverySubmissionService::class)->submit(
            $this->order->id,
            app(DataSiteBuilderDataProvider::class),
        ));
        Http::assertNothingSent();
    }

    private function fakeCatalogueAndPurchase(array $purchaseBody, int $purchaseStatus = 200): void
    {
        Http::fake(function ($request) use ($purchaseBody, $purchaseStatus) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/api/v1/catalogue') {
                return Http::response($this->catalogueBody());
            }

            if ($path === '/api/buy-data') {
                return Http::response($purchaseBody, $purchaseStatus);
            }

            return Http::response(['status' => 'error'], 404);
        });
    }

    private function catalogueBody(): array
    {
        return [
            'status' => 'success',
            'data' => ['bundles' => [[
                'id' => self::SUPPLIER_BUNDLE_ID,
                'network' => 'mtn',
                'type' => 'cheap',
                'volume_mb' => 1024,
                'price' => 4.00,
                'currency' => 'GHS',
            ]]],
        ];
    }
}
