<?php

namespace Tests\Feature;

use App\Livewire\Portal\BuyData;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class PortalPurchaseFlowTest extends TestCase
{
    use RefreshDatabase;

    private Product $bundle;

    protected function setUp(): void
    {
        parent::setUp();
        $network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);
        $this->bundle = Product::create([
            'network_id' => $network->id, 'sku' => 'MTN-TEST', 'name' => 'MTN 1 GB',
            'volume_mb' => 1000, 'validity_days' => 30,
            'base_price_pesewas' => 387, 'selling_price_pesewas' => 550,
        ]);
    }

    public function test_catalog_is_visible_without_a_phone_or_account_and_hides_costs(): void
    {
        Livewire::test(BuyData::class)->assertSee('1 GB')->assertSee('GHS 5.50')
            ->assertDontSee('3.87')->assertDontSee('base_price_pesewas');
        $this->bundle->update(['is_active' => false]);
        Livewire::test(BuyData::class)->assertDontSee('GHS 5.50');
    }

    public function test_browse_only_notice_is_shown_when_delivery_is_unavailable(): void
    {
        app(\App\Services\SettingsService::class)->set('delivery.driver', 'mock');
        Livewire::test(BuyData::class)->assertSee('Online ordering is temporarily unavailable')
            ->assertSee('GHS 5.50');
    }

    public function test_customer_delivery_notice_is_optional(): void
    {
        $settings = app(\App\Services\SettingsService::class);
        $settings->set('business.delivery_notice', 'MTN delivery may take longer today.');
        Livewire::test(BuyData::class)->assertSee('MTN delivery may take longer today.');
        $settings->set('business.delivery_notice', '');
        Livewire::test(BuyData::class)->assertDontSee('MTN delivery may take longer today.');
    }

    public function test_bundle_search_filters_and_clears_selection(): void
    {
        Livewire::test(BuyData::class)->call('selectProduct', $this->bundle->id)
            ->set('bundleSearch', 'no matching bundle')->assertSet('productId', null)
            ->assertDontSee('GHS 5.50')->set('bundleSearch', 'MTN')->assertSee('GHS 5.50');
    }

    public function test_filters_can_be_cleared(): void
    {
        Livewire::test(BuyData::class)->call('browseNetwork', $this->bundle->network_id)
            ->set('bundleSearch', 'no matching bundle')->assertSee('Clear filters')
            ->call('clearFilters')->assertSet('networkId', null)->assertSet('bundleSearch', '')
            ->assertSee('GHS 5.50')->assertDontSee('Clear filters');
    }
    public function test_size_search_matches_exact_volume(): void
    {
        Product::create([
            'network_id' => $this->bundle->network_id, 'sku' => 'MTN-15GB',
            'name' => 'MTN 15GB', 'volume_mb' => 15000,
            'base_price_pesewas' => 4000, 'selling_price_pesewas' => 5000,
        ]);
        Livewire::test(BuyData::class)->set('bundleSearch', '1 GB')
            ->assertSee('GHS 5.50')->assertDontSee('GHS 50.00')
            ->set('bundleSearch', '15000 MB')->assertSee('GHS 50.00')->assertDontSee('GHS 5.50');
    }

    public function test_selected_bundle_can_be_cleared(): void
    {
        Livewire::test(BuyData::class)->call('selectProduct', $this->bundle->id)
            ->assertSee('Selected bundle')->call('clearSelection')
            ->assertSet('productId', null)->assertDontSee('Clear selection');
    }

    public function test_review_is_required_and_recipient_change_invalidates_review(): void
    {
        $screen = Livewire::test(BuyData::class)->call('checkout')
            ->assertSet('reviewing', false)->assertSet('error', 'Review your bundle and recipient before continuing to payment.')
            ->set('recipient', '0244123456')->call('selectProduct', $this->bundle->id)
            ->call('review')->assertSet('reviewing', true)->assertSee('Review your order');
        $screen->set('recipient', '0244123457')->assertSet('reviewing', false)->assertSet('reviewedPrice', null);
        $this->assertSame(0, Order::count());
    }

    public function test_mismatched_network_cannot_be_reviewed(): void
    {
        Livewire::test(BuyData::class)->set('recipient', '0204123456')
            ->call('selectProduct', $this->bundle->id)->call('review')
            ->assertSet('reviewing', false)->assertSee('same network');
        $this->assertSame(0, Order::count());
    }

    public function test_unconfigured_payment_does_not_create_an_order(): void
    {
        config(['services.paystack.secret' => null]);
        Livewire::test(BuyData::class)->set('recipient', '0244123456')
            ->call('selectProduct', $this->bundle->id)->call('review')->call('checkout')
            ->assertSee('Online payment is not available yet');
        $this->assertSame(0, Order::count());
    }

    public function test_price_change_requires_new_review_before_creating_order(): void
    {
        config(['services.paystack.secret' => 'sk_test_local']);
        $screen = Livewire::test(BuyData::class)->set('recipient', '0244123456')
            ->call('selectProduct', $this->bundle->id)->call('review');
        $this->bundle->update(['selling_price_pesewas' => 650]);
        $screen->call('checkout')->assertSet('reviewing', false)->assertSee('review the current price');
        $this->assertSame(0, Order::count());
    }

    public function test_reviewed_order_opens_payment_with_the_selling_price(): void
    {
        $this->enableDataSiteBuilderTestMode($this->bundle, 'sk_test_local');
        Http::preventStrayRequests();
        Http::fake(['https://api.paystack.co/transaction/initialize' => Http::response([
            'status' => true, 'data' => ['authorization_url' => 'https://example.test/pay', 'access_code' => 'local', 'reference' => 'local'],
        ])]);
        Livewire::test(BuyData::class)->call('selectProduct', $this->bundle->id)
            ->set('recipient', '0244123456')->assertSet('productId', $this->bundle->id)
            ->call('review')->call('checkout')->assertRedirect('https://example.test/pay');
        $this->assertSame(1, Order::count());
        $this->assertSame('pending', Order::first()->status->value);
        Http::assertSent(fn ($request) => $request['amount'] === 550 && $request['currency'] === 'GHS');
    }
}
