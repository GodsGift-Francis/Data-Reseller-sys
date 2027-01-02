<?php

declare(strict_types=1);

use App\Http\Controllers\DeliveryWebhookController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\UssdController;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PortalController::class, 'home'])->name('portal.home');
Route::get('/payment/callback', [PortalController::class, 'callback'])->name('portal.callback');
Route::get('/order/{reference}', [PortalController::class, 'status'])->name('portal.status');

/*
 * Webhooks are POSTed by machines that have no CSRF token. They are excluded from
 * CSRF in bootstrap/app.php and authenticated by signature instead, which is the
 * stronger check anyway.
 */
Route::post('/webhooks/paystack', [PaymentWebhookController::class, 'paystack'])
    ->name('webhooks.paystack');

/* Async delivery confirmation. Signed with the per-provider webhook secret
   from Settings > Delivery; unsigned events are rejected, never resolved. */
Route::post('/webhooks/delivery/{provider}', [DeliveryWebhookController::class, 'handle'])
    ->whereIn('provider', ['primary', 'secondary'])
    ->middleware('throttle:300,1')
    ->name('webhooks.delivery');

Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify']);
Route::post('/webhooks/ussd', [UssdController::class, 'handle'])
    ->middleware('throttle:300,1')
    ->name('webhooks.ussd');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'handle'])
    ->name('webhooks.whatsapp');

/* Point the uptime monitor here, not at /. It checks the things that cost money. */
Route::get('/health', HealthController::class)->name('health');
