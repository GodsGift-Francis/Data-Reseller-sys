<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Product;
use App\Services\SettingsService;
use Database\Seeders\PreviewSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreviewSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_has_no_default_accounts_seeds_the_mapped_catalog_and_keeps_orders_closed(): void
    {
        $this->seed(PreviewSeeder::class);
        $this->assertSame(0, User::count());
        $this->assertSame(30, Product::count());
        $this->assertSame(27, Product::where('is_active', true)->count());
        $this->assertSame(27, Product::where('is_active', true)->whereNotNull('provider_code')->count());
        $this->assertFalse(app(SettingsService::class)->get('orders.enabled'));
        $this->assertSame('', app(SettingsService::class)->get('business.whatsapp'));
    }

    public function test_production_rejects_development_default_owner_seed(): void
    {
        $this->app->instance('env', 'production');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Use PreviewSeeder');
        (new DatabaseSeeder)->run();
    }
}
