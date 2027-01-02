<?php

declare(strict_types=1);

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\PaymentService;
use App\Services\SettingsService;
use App\Services\SmsService;

beforeEach(function () {
    $this->network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);

    foreach ([1, 2, 3, 4, 5, 6] as $gb) {
        Product::create([
            'network_id' => $this->network->id,
            'sku' => "MTN-{$gb}GB-0D",
            'name' => "MTN {$gb}GB",
            'volume_mb' => $gb * 1000,
            'validity_days' => 0,
            'base_price_pesewas' => $gb * 350,
            'selling_price_pesewas' => $gb * 500,
        ]);
    }

    $this->mock(PaymentService::class, function ($m) {
        $m->shouldReceive('initialise')->andReturn([
            'authorization_url' => 'https://checkout.paystack.com/x',
            'access_code' => 'x',
            'reference' => 'x',
        ]);
        $m->shouldReceive('chargeMobileMoney')->andReturn([
            'status' => 'send_otp',
            'reference' => 'DTR-TEST1234',
            'display_text' => 'Approve prompt on your phone.',
        ]);
    });

    $this->mock(SmsService::class, fn ($m) => $m->shouldReceive('send')->andReturnTrue());
});

it('opens a USSD session with the main menu', function () {
    $this->postJson('/webhooks/ussd', [
        'sessionID' => 's1',
        'msisdn' => '233244123456',
        'newSession' => true,
    ])
        ->assertOk()
        ->assertJson(['continueSession' => true]);
});

it('paginates bundles, confirms the order, and closes the session', function () {
    $this->postJson('/webhooks/ussd', ['sessionID' => 's2', 'msisdn' => '233244123456', 'newSession' => true]);

    // 1. Buy for my line -> Page 1 (bundles 1..4) with 9.Next
    $page1 = $this->postJson('/webhooks/ussd', [
        'sessionID' => 's2', 'msisdn' => '233244123456', 'newSession' => false, 'userData' => '1',
    ])->assertOk()->assertJson(['continueSession' => true]);

    expect($page1->json('message'))->toContain('9.Next')
        ->and(mb_strlen($page1->json('message')))->toBeLessThanOrEqual(160);

    // 9. Next -> Page 2 (bundles 5..6) with 8.Prev
    $page2 = $this->postJson('/webhooks/ussd', [
        'sessionID' => 's2', 'msisdn' => '233244123456', 'newSession' => false, 'userData' => '9',
    ])->assertOk()->assertJson(['continueSession' => true]);

    expect($page2->json('message'))->toContain('8.Prev')
        ->and($page2->json('message'))->toContain('5 GB')
        ->and(mb_strlen($page2->json('message')))->toBeLessThanOrEqual(160);

    // Select bundle #5 -> Confirmation screen (no order yet!)
    $confirm = $this->postJson('/webhooks/ussd', [
        'sessionID' => 's2', 'msisdn' => '233244123456', 'newSession' => false, 'userData' => '5',
    ])->assertOk()->assertJson(['continueSession' => true]);

    expect($confirm->json('message'))->toContain('Confirm order')
        ->and(Order::count())->toBe(0);

    // 1. Confirm -> Order placed & SMS link sent
    $final = $this->postJson('/webhooks/ussd', [
        'sessionID' => 's2', 'msisdn' => '233244123456', 'newSession' => false, 'userData' => '1',
    ])->assertOk()->assertJson(['continueSession' => false]);

    $order = Order::first();

    expect($order)->not->toBeNull()
        ->and($order->recipient_msisdn)->toBe('+233244123456')
        ->and($order->channel)->toBe(OrderChannel::Ussd)
        ->and($order->selling_price_pesewas)->toBe(2500)
        ->and(mb_strlen($final->json('message')))->toBeLessThanOrEqual(160);
});

it('tracks an existing order via USSD option 3', function () {
    $customer = Customer::create(['msisdn' => '+233244123456']);
    $product = Product::first();

    $order = Order::create([
        'reference' => 'DTR-TRACK123',
        'customer_id' => $customer->id,
        'product_id' => $product->id,
        'recipient_msisdn' => '+233244123456',
        'status' => OrderStatus::Delivered,
        'channel' => OrderChannel::Ussd,
        'base_price_pesewas' => $product->base_price_pesewas,
        'selling_price_pesewas' => $product->selling_price_pesewas,
    ]);

    $this->postJson('/webhooks/ussd', ['sessionID' => 's-track', 'msisdn' => '233244123456', 'newSession' => true]);
    $this->postJson('/webhooks/ussd', ['sessionID' => 's-track', 'msisdn' => '233244123456', 'newSession' => false, 'userData' => '3'])
        ->assertOk()->assertJson(['continueSession' => true]);

    $status = $this->postJson('/webhooks/ussd', [
        'sessionID' => 's-track', 'msisdn' => '233244123456', 'newSession' => false, 'userData' => 'TRACK123',
    ])->assertOk()->assertJson(['continueSession' => false]);

    expect($status->json('message'))->toContain($order->reference)
        ->and($status->json('message'))->toContain('Delivered');
});

it('supports Hubtel JSON protocol', function () {
    $this->postJson('/webhooks/ussd', [
        'SessionId' => 'hub-1',
        'Mobile' => '233244123456',
        'Type' => 'Initiation',
        'Message' => '*415*13*1226#',
    ])
        ->assertOk()
        ->assertJson([
            'ResponseCode' => '0000',
            'Type' => 'Response',
            'SessionId' => 'hub-1',
        ]);
});

it('supports Africa\'s Talking CON/END text protocol', function () {
    $res = $this->post('/webhooks/ussd', [
        'sessionId' => 'at-1',
        'phoneNumber' => '+233244123456',
        'serviceCode' => '*415*13*1226#',
        'text' => '',
    ])->assertOk();

    expect($res->getContent())->toStartWith('CON ');
});

it('rejects unauthorized requests when a webhook secret is configured', function () {
    app(SettingsService::class)->set('ussd.webhook_secret', 'super-secret', 'ussd', encrypted: true);

    $this->postJson('/webhooks/ussd', [
        'sessionID' => 's-auth',
        'msisdn' => '233244123456',
        'newSession' => true,
    ])->assertStatus(401);

    $this->withHeader('X-USSD-Secret', 'super-secret')->postJson('/webhooks/ussd', [
        'sessionID' => 's-auth',
        'msisdn' => '233244123456',
        'newSession' => true,
    ])->assertOk();
});
