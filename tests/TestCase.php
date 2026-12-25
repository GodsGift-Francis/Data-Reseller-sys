<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function enableDataSiteBuilderTestMode(\App\Models\Product $product, string $paystackSecret = 'sk_test_fixture'): void
    {
        $settings = app(\App\Services\SettingsService::class);
        $settings->set('delivery.driver', 'datasitebuilder', 'delivery');
        $settings->set('datasitebuilder.environment', 'test', 'datasitebuilder');
        $settings->set('datasitebuilder.test_api_key', 'rd_test_automated_fixture', 'datasitebuilder');
        $product->forceFill(['provider_code' => '0123456789abcdef01234567'])->save();
        config(['services.paystack.secret' => $paystackSecret]);
    }
}
