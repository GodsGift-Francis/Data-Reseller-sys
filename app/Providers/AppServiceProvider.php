<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\DataProvider;
use App\Models\Network;
use App\Models\Product;
use App\Models\Setting;
use App\Observers\AuditObserver;
use App\Observers\NetworkObserver;
use App\Observers\ProductObserver;
use App\Policies\ProductPolicy;
use App\Services\Providers\FailoverDataProvider;
use App\Services\Providers\HttpDataProvider;
use App\Services\Providers\KorbaDataProvider;
use App\Services\Providers\DataSiteBuilderDataProvider;
use App\Services\Providers\MockDataProvider;
use App\Services\MsisdnService;
use App\Services\SettingsService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        /* Which upstream actually loads the bundle is a runtime decision, so it can
           be switched from Settings without a deploy, and so CI never touches a real
           provider. The mock is the default precisely because taking live money with
           a half-configured upstream is worse than not taking it at all. */
        $this->app->bind(DataProvider::class, function ($app) {
            $settings = $app->make(SettingsService::class);
            $driver = $settings->get('delivery.driver', 'mock');

            return match ($driver) {
                'http' => $app->make(HttpDataProvider::class),
                'korba' => $app->make(KorbaDataProvider::class),
                'datasitebuilder' => $app->make(DataSiteBuilderDataProvider::class),
                'failover' => new FailoverDataProvider([
                    /* Primary reads delivery.*, secondary reads delivery.secondary.*,
                       so both are the same code with two field sets in Settings. */
                    new HttpDataProvider($settings, $app->make(MsisdnService::class), 'delivery'),
                    new HttpDataProvider($settings, $app->make(MsisdnService::class), 'delivery.secondary'),
                ]),
                default => $app->make(MockDataProvider::class),
            };
        });
    }

    public function boot(): void
    {
        /* A price edit is the highest-risk write in the system. Audit every one. */
        Product::observe(AuditObserver::class);
        Product::observe(ProductObserver::class);
        Network::observe(NetworkObserver::class);
        Setting::observe(AuditObserver::class);

        Gate::policy(Product::class, ProductPolicy::class);

        /* Lazy loading in a loop is how a fast dashboard becomes a slow one.
           Fail loudly in development instead of silently in production. */
        Model::preventLazyLoading(! app()->isProduction());
        Model::preventSilentlyDiscardingAttributes(! app()->isProduction());

        if (app()->isProduction()) {
            URL::forceScheme('https');
        }
    }
}
