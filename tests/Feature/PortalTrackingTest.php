<?php

namespace Tests\Feature;

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PortalTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_reference_lookup_redirects_to_local_order_route(): void
    {
        $this->get('/track?reference=SDG-EXAMPLE')->assertRedirect('/order/SDG-EXAMPLE');
    }

    public function test_lookup_rejects_external_urls_and_missing_reference(): void
    {
        $this->from('/')->get('/track?reference=https://example.com')->assertRedirect('/')->assertSessionHasErrors('reference');
        $this->from('/')->get('/track')->assertSessionHasErrors('reference');
    }

    public function test_unknown_reference_does_not_disclose_an_order(): void
    {
        $this->get('/order/SDG-NOT-FOUND')->assertNotFound();
    }

    public function test_order_progress_shows_confirmed_milestones_and_masks_recipient(): void
    {
        $network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);
        $product = Product::create([
            'network_id' => $network->id, 'sku' => 'MTN-TEST', 'name' => 'MTN 1GB',
            'volume_mb' => 1000, 'base_price_pesewas' => 400, 'selling_price_pesewas' => 550,
        ]);
        $customer = Customer::create(['msisdn' => '+233244123456']);
        $order = Order::create([
            'reference' => 'SDG-TEST1234', 'customer_id' => $customer->id,
            'product_id' => $product->id, 'recipient_msisdn' => '+233244123456',
            'status' => OrderStatus::Processing, 'channel' => OrderChannel::Portal,
            'base_price_pesewas' => 400, 'selling_price_pesewas' => 550, 'paid_at' => now(),
        ]);
        $this->get('/order/'.$order->reference)->assertOk()
            ->assertSee('Order progress')->assertSee('Payment confirmed')
            ->assertSee('Not confirmed')->assertDontSee('+233244123456');
    }
}
