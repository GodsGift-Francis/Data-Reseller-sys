<?php

declare(strict_types=1);

use App\Support\TrustedProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * B6: behind Caddy -> nginx -> php-fpm, Laravel must see the real client IP
 * and https scheme from X-Forwarded-* (throttles and generated URLs depend
 * on it), but only when the immediate peer is a trusted proxy. A public
 * client spoofing those headers must gain nothing.
 */
beforeEach(function () {
    Route::get('/_test/proxy-echo', fn (Request $request) => response()->json([
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
        'url' => $request->url(),
    ]));
});

it('parses the TRUSTED_PROXIES env value', function () {
    expect(TrustedProxies::parse(null))->toBe(TrustedProxies::DEFAULTS)
        ->and(TrustedProxies::parse(''))->toBe(TrustedProxies::DEFAULTS)
        ->and(TrustedProxies::parse('*'))->toBe('*')
        ->and(TrustedProxies::parse('none'))->toBeNull()
        ->and(TrustedProxies::parse('127.0.0.1, 172.18.0.0/16'))->toBe(['127.0.0.1', '172.18.0.0/16']);
});

it('believes forwarded headers from a private docker proxy hop', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5'])
        ->withHeaders([
            'X-Forwarded-For' => '41.66.10.20',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'datari.example',
        ])
        ->get('/_test/proxy-echo')
        ->assertOk()
        ->assertJsonPath('ip', '41.66.10.20')
        ->assertJsonPath('secure', true)
        ->assertJsonPath('url', 'https://datari.example/_test/proxy-echo');
});

it('ignores forwarded headers spoofed by a public client', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->withHeaders([
            'X-Forwarded-For' => '41.66.10.20',
            'X-Forwarded-Proto' => 'https',
        ])
        ->get('/_test/proxy-echo')
        ->assertOk()
        ->assertJsonPath('ip', '203.0.113.9')
        ->assertJsonPath('secure', false);
});
