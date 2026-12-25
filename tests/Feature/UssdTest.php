<?php

declare(strict_types=1);

use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Services\PaymentService;

beforeEach(function () {
    $network = Network::create(['code' => 'mtn', 'name' => 'MTN', 'msisdn_prefixes' => ['24']]);

    $product = Product::create([
        'network_id' => $network->id,
        'sku' => 'MTN-1GB-30D',
        'name' => 'MTN 1GB',
        'volume_mb' => 1000,
        'validity_days' => 30,
        'base_price_pesewas' => 400,
        'selling_price_pesewas' => 500,
    ]);
    $this->enableDataSiteBuilderTestMode($product);

    $this->mock(PaymentService::class, function ($m) {
        $m->shouldReceive('matchesDataSiteBuilderEnvironment')->with('test')->andReturnTrue();
        $m->shouldReceive('initialise')->andReturn([
            'authorization_url' => 'https://checkout.paystack.com/x',
            'access_code' => 'x',
            'reference' => 'x',
        ]);
    });
});

it('opens a session and keeps it open', function () {
    $this->postJson('/webhooks/ussd', [
        'sessionID' => 's1',
        'msisdn' => '233244123456',
        'newSession' => true,
    ])
        ->assertOk()
        ->assertJson(['continueSession' => true]);
});

it('sells a bundle in three screens and closes the session', function () {
    $this->postJson('/webhooks/ussd', ['sessionID' => 's2', 'msisdn' => '233244123456', 'newSession' => true]);

    /* "1" on the first screen means "load my own line". */
    $this->postJson('/webhooks/ussd', [
        'sessionID' => 's2', 'msisdn' => '233244123456', 'newSession' => false, 'userData' => '1',
    ])->assertOk()->assertJson(['continueSession' => true]);

    $final = $this->postJson('/webhooks/ussd', [
        'sessionID' => 's2', 'msisdn' => '233244123456', 'newSession' => false, 'userData' => '1',
    ])->assertOk();

    $final->assertJson(['continueSession' => false]);

    $order = Order::first();

    expect($order)->not->toBeNull()
        ->and($order->recipient_msisdn)->toBe('+233244123456')
        ->and($order->channel->value)->toBe('ussd');
});

it('never sends a screen longer than a handset will display', function () {
    $this->postJson('/webhooks/ussd', ['sessionID' => 's3', 'msisdn' => '233244123456', 'newSession' => true]);

    $response = $this->postJson('/webhooks/ussd', [
        'sessionID' => 's3', 'msisdn' => '233244123456', 'newSession' => false, 'userData' => '1',
    ]);

    expect(mb_strlen($response->json('message')))->toBeLessThanOrEqual(160);
});
