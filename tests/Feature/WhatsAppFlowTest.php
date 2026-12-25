<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Network;
use App\Models\Order;
use App\Models\Product;
use App\Models\WhatsAppMessage;
use App\Services\PaymentService;
use App\Services\WhatsAppConversationService;
use App\Services\WhatsAppService;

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

    /* The network and the payment gateway are stubbed. The state machine is not. */
    $this->mock(WhatsAppService::class, fn ($m) => $m->shouldReceive('sendText')->andReturnNull());

    $this->mock(PaymentService::class, function ($m) {
        $m->shouldReceive('matchesDataSiteBuilderEnvironment')->with('test')->andReturnTrue();
        $m->shouldReceive('initialise')->andReturn([
            'authorization_url' => 'https://checkout.paystack.com/abc123',
            'access_code' => 'abc123',
            'reference' => 'ref',
        ]);
    });

    $this->service = app(WhatsAppConversationService::class);
});

it('takes an order from a number and a menu choice', function () {
    $this->service->handleInbound('233244123456', '0244123456', 'wamid.1');

    $this->service->handleInbound('233244123456', '1', 'wamid.2');

    $order = Order::first();

    expect($order)->not->toBeNull()
        ->and($order->recipient_msisdn)->toBe('+233244123456')
        ->and($order->status)->toBe(OrderStatus::Pending)
        ->and($order->selling_price_pesewas)->toBe(500);
});

it('ignores a replayed webhook so one message cannot become two orders', function () {
    $this->service->handleInbound('233244123456', '0244123456', 'wamid.1');
    $this->service->handleInbound('233244123456', '0244123456', 'wamid.1');   // Meta retry

    expect(WhatsAppMessage::where('direction', 'inbound')->count())->toBe(1);
});

it('asks again rather than guessing when the number is not valid', function () {
    $this->service->handleInbound('233244123456', 'hello', 'wamid.9');

    expect(Order::count())->toBe(0);
});
