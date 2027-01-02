<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->profile()
            /* One password stands between a stranger and the cost prices, the customer
               list and the ability to change what customers are charged. That is not
               enough. App-based 2FA, no SMS: SIM swap is a live problem in Ghana. */
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable(),
            ])
            ->passwordReset()
            ->colors([
                'primary' => Color::hex('#047857'),
                'danger' => Color::Rose,
                'warning' => Color::Amber,
                'success' => Color::Teal,
                'info' => Color::Sky,
            ])
            ->font('Inter')
            ->brandName('Datari')
            ->brandLogo(fn () => asset('images/datari-logo-light.svg'))
            ->darkModeBrandLogo(fn () => asset('images/datari-logo-dark.svg'))
            ->brandLogoHeight('2rem')
            ->favicon(fn () => asset('favicon.svg'))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->pages([Dashboard::class])
            ->databaseNotifications()
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
