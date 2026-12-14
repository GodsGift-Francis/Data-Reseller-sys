<?php

namespace Tests\Feature;

use App\Contracts\DataProvider;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\Providers\KorbaSandboxClient;
use App\Services\Providers\KorbaSigner;
use App\Services\Providers\MockDataProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider as Cases;
use Tests\TestCase;

class KorbaSandboxClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['korba.sandbox_enabled' => false, 'korba.client_id' => 2,
            'korba.client_key' => 'fixture-client', 'korba.secret_key' => 'fixture-secret',
            'korba.callback_url' => 'https://example.test/callbacks/korba']);
    }

    private function order(string $network = 'mtn'): Order
    {
        $product = new Product(['provider_code' => '1001']);
        $product->setRelation('network', new Network(['code' => $network]));
        $order = new Order(['reference' => 'X13454', 'recipient_msisdn' => '+233244123456',
            'base_price_pesewas' => 419, 'selling_price_pesewas' => 550]);
        $order->setRelation('product', $product);

        return $order;
    }

    public function test_hmac_matches_an_independent_fixed_vector(): void
    {
        $this->assertSame('HMAC fixture-client:0d8170d4fa66ef87b8f2ae1e7a6efdbba882c3b0a496e964c2dc45bc0693fdf0',
            app(KorbaSigner::class)->authorization(['transaction_id' => 'X13454', 'client_id' => 2], 'fixture-client', 'fixture-secret'));
    }

    public static function networks(): array
    {
        return [
            ['mtn', 'mtn_data_topup/', 'product_id'],
            ['telecel', 'vodafone_data_topup/', 'bundle_id'],
            ['airteltigo', 'airteltigo_data_topup/', 'product_id'],
        ];
    }

    #[Cases('networks')]
    public function test_preview_maps_network_without_sending_or_exposing_secrets(string $network, string $path, string $field): void
    {
        $preview = app(KorbaSandboxClient::class)->purchasePreview($this->order($network));
        $this->assertSame('https://testxchange.korba365.com/api/v1.0/'.$path, $preview['url']);
        $this->assertSame('1001', $preview['payload'][$field]);
        $this->assertSame('4.19', $preview['payload']['amount']);
        $this->assertSame('0244123456', $preview['payload']['customer_number']);
        $this->assertSame('X13454', $preview['payload']['transaction_id']);
        $this->assertFalse($preview['submission_enabled']);
        $this->assertStringNotContainsString('fixture-secret', json_encode($preview));
        $this->assertStringNotContainsString('fixture-client', json_encode($preview));
        $this->assertSame(0, Order::count());
        Http::assertNothingSent();
    }

    public function test_sandbox_lookups_require_explicit_enablement(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('disabled');
        app(KorbaSandboxClient::class)->lookupTransaction('X13454');
    }

    public function test_status_lookup_is_signed_read_only_and_fixed_to_sandbox(): void
    {
        config(['korba.sandbox_enabled' => true, 'korba.base_url' => 'https://xchange.korba365.com/api/v1.0/']);
        Http::fake(['testxchange.korba365.com/api/v1.0/transaction_status/' => Http::response([
            'success' => true, 'status' => 'success', 'transaction_id' => 'X13454', 'korba_trans_id' => 'YY422',
        ])]);
        $result = app(KorbaSandboxClient::class)->lookupTransaction('X13454');
        $this->assertTrue($result['evidence_only']);
        $this->assertFalse($result['order_updated']);
        $this->assertArrayNotHasKey('state', $result);
        $this->assertSame('success', $result['body']['status']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://testxchange.korba365.com/api/v1.0/transaction_status/'
            && $request->hasHeader('Authorization', 'HMAC fixture-client:0d8170d4fa66ef87b8f2ae1e7a6efdbba882c3b0a496e964c2dc45bc0693fdf0')
            && $request['transaction_id'] === 'X13454');
        $this->assertSame(0, Order::count());
    }

    public function test_catalog_lookup_uses_the_selected_networks_documented_path(): void
    {
        config(['korba.sandbox_enabled' => true]);
        Http::fake(['testxchange.korba365.com/api/v1.0/get_vodafonedata_product_id/' => Http::response(['success' => true, 'results' => []])]);
        app(KorbaSandboxClient::class)->lookupBundles('telecel');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['client_id'] === 2 && count($request->data()) === 1);
    }

    public function test_sandbox_does_not_follow_redirects(): void
    {
        config(['korba.sandbox_enabled' => true]);
        Http::fake(['testxchange.korba365.com/*' => Http::response('', 302, ['Location' => 'https://xchange.korba365.com/'])]);
        try {
            app(KorbaSandboxClient::class)->lookupTransaction('X13454');
            $this->fail('Redirect response accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('successful JSON', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_http_200_not_found_is_evidence_not_permission_to_resubmit(): void
    {
        config(['korba.sandbox_enabled' => true]);
        Http::fake(['testxchange.korba365.com/*' => Http::response(['success' => false, 'error_code' => 421])]);
        $result = app(KorbaSandboxClient::class)->lookupTransaction('X13454');
        $this->assertFalse($result['body']['success']);
        $this->assertFalse($result['order_updated']);
        $this->assertArrayNotHasKey('state', $result);
        Http::assertSentCount(1);
    }

    public function test_invalid_preview_input_cannot_be_built(): void
    {
        $order = $this->order();
        $order->base_price_pesewas = 0;
        $this->expectException(\InvalidArgumentException::class);
        app(KorbaSandboxClient::class)->purchasePreview($order);
    }

    public function test_empty_signing_keys_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(KorbaSigner::class)->authorization(['client_id' => 2], '', '');
    }

    public function test_evaluation_client_does_not_replace_mock_delivery(): void
    {
        $this->assertInstanceOf(MockDataProvider::class, app(DataProvider::class));
        $this->assertFalse(is_subclass_of(KorbaSandboxClient::class, DataProvider::class));
    }
}
