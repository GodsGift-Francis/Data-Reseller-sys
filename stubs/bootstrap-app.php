<?php

/*
 * This replaces the stock bootstrap/app.php. The only change from Laravel's default
 * is the CSRF exclusion for the two webhook routes.
 */

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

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
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
