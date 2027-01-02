<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Which reverse proxies Laravel may believe X-Forwarded-* headers from.
 *
 * In production the chain is Caddy (TLS, on the host) -> nginx container
 * (published on 127.0.0.1 only) -> php-fpm. php-fpm therefore sees the nginx
 * container's private Docker address as REMOTE_ADDR, and the real client IP
 * and scheme only exist in X-Forwarded-For / X-Forwarded-Proto. Without
 * trusting that hop, generated URLs are http://, secure cookies misbehave,
 * and every IP throttle (checkout, USSD, webhooks) buckets all customers
 * together under one address.
 *
 * The default trusts loopback and private ranges only: enough for Caddy on
 * the same host and the Docker bridge, never a public address. That is only
 * safe while nothing except the proxy can reach the app — which is why
 * docker-compose publishes the web port on 127.0.0.1 and php-fpm's port is
 * not published at all. Set TRUSTED_PROXIES in .env to override: a comma
 * separated list of IPs/CIDRs, or "*" to trust every hop (only behind a
 * proxy that is provably the sole entry point), or "none" to trust nobody.
 */
final class TrustedProxies
{
    /** @var list<string> */
    public const DEFAULTS = [
        '127.0.0.0/8',
        '::1',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
    ];

    /**
     * @return list<string>|string|null null means "trust no proxies"
     */
    public static function parse(?string $value): array|string|null
    {
        $value = trim((string) $value);

        if ($value === '') {
            return self::DEFAULTS;
        }

        if ($value === '*') {
            return '*';
        }

        if (strtolower($value) === 'none') {
            return null;
        }

        $proxies = array_values(array_filter(array_map('trim', explode(',', $value))));

        return $proxies === [] ? self::DEFAULTS : $proxies;
    }
}
