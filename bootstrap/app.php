<?php

/*
 * This replaces the stock bootstrap/app.php. Two changes from Laravel's default:
 *
 * 1. CSRF exclusion for the webhook routes.
 * 2. Trusted proxies, so that behind Caddy (TLS) -> nginx -> php-fpm Laravel
 *    sees the real client IP and https scheme. See App\Support\TrustedProxies
 *    for the defaults and the TRUSTED_PROXIES override.
 */

use App\Support\TrustedProxies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /* Webhooks are POSTed by Paystack and Meta, which have no CSRF token.
           They authenticate by signature instead, which is the stronger check. */
        $middleware->validateCsrfTokens(except: [
            'webhooks/paystack',
            'webhooks/delivery/*',
            'webhooks/whatsapp',
            'webhooks/ussd',
        ]);

        $middleware->trustProxies(
            at: TrustedProxies::parse(env('TRUSTED_PROXIES')),
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
