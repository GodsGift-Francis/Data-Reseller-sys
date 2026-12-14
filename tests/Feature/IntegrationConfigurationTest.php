<?php

namespace Tests\Feature;

use App\Services\PaymentService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class IntegrationConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_key_cannot_authenticate_a_webhook(): void
    {
        config(['services.paystack.secret' => null]);
        $payload = '{"event":"charge.success"}';
        $this->assertFalse(app(PaymentService::class)->isValidWebhookSignature($payload, hash_hmac('sha512', $payload, '')));
    }

    public function test_configured_key_still_authenticates_its_signature(): void
    {
        config(['services.paystack.secret' => 'sk_test_private']);
        $payload = '{"event":"charge.success"}';
        $service = app(PaymentService::class);
        $this->assertTrue($service->isValidWebhookSignature($payload, hash_hmac('sha512', $payload, 'sk_test_private')));
        $this->assertFalse($service->isValidWebhookSignature($payload, 'wrong'));
    }

    public function test_configuration_inspection_has_no_network_requests_or_secrets(): void
    {
        Http::preventStrayRequests();
        config(['services.paystack.secret' => 'sk_test_do_not_print', 'app.url' => 'http://localhost']);
        $settings = app(SettingsService::class);
        $settings->set('delivery.driver', 'mock', 'delivery');
        $settings->set('delivery.auth_token', 'supplier-do-not-print', 'delivery', true);
        $this->assertSame(1, Artisan::call('integrations:check', ['--json' => true]));
        $output = Artisan::output();
        $this->assertStringNotContainsString('sk_test_do_not_print', $output);
        $this->assertStringNotContainsString('supplier-do-not-print', $output);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['production_ready']);
        $this->assertFalse($report['configuration_complete']);
        $checks = collect($report['checks'])->keyBy('check');
        $this->assertFalse($checks['Delivery driver']['configured']);
        $this->assertTrue($checks['Delivery URL']['configured']);
        $this->assertStringContainsString('Not applicable', $checks['Delivery URL']['detail']);
        $this->assertTrue($checks['Delivery credentials']['configured']);
        Http::assertNothingSent();
    }
}
