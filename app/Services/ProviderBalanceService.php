<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sprint 5. Datari holds a prepaid float with the upstream aggregator. The moment it
 * runs dry, every order fails and auto-refunds, so you lose the sale and look broken
 * at the same time, and you find out from angry customers. This reads the upstream
 * wallet so an alarm can fire before that happens.
 *
 * Configured in Settings > Delivery:
 *   delivery.balance_endpoint   the provider's balance URL
 *   delivery.balance_path       dot path to the number in the response (e.g. data.balance)
 *   delivery.balance_unit       pesewas | cedis
 *
 * The failover provider keeps the same keys under delivery.secondary.*, so
 * every method takes a settings prefix and defaults to the primary.
 */
class ProviderBalanceService
{
    public function __construct(private readonly SettingsService $settings) {}

    /** @return int|null  balance in pesewas, or null if it could not be read */
    public function balancePesewas(string $prefix = 'delivery'): ?int
    {
        $prefix = rtrim($prefix, '.');
        $endpoint = (string) $this->settings->get("{$prefix}.balance_endpoint", '');

        if ($endpoint === '') {
            return null;
        }

        $client = Http::acceptJson()->timeout(20);

        $client = match ($this->settings->get("{$prefix}.auth_type", 'bearer')) {
            'bearer' => $client->withToken((string) $this->settings->get("{$prefix}.auth_token")),
            'api_key' => $client->withHeaders([
                (string) $this->settings->get("{$prefix}.auth_header", 'X-API-Key') => (string) $this->settings->get("{$prefix}.auth_token"),
            ]),
            default => $client,
        };

        try {
            $response = $client->get($endpoint);
        } catch (ConnectionException $e) {
            /* Unreachable is not a reading. Per the docblock: no alert, no
               crash — the next hourly run tries again (finding F2). */
            Log::warning('Could not reach provider balance endpoint', [
                'provider' => $prefix,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::warning('Could not read provider balance', ['provider' => $prefix, 'status' => $response->status()]);

            return null;
        }

        $raw = Arr::get($response->json() ?? [], (string) ($this->settings->get("{$prefix}.balance_path") ?? 'balance'));

        if ($raw === null || ! is_numeric($raw)) {
            return null;
        }

        return ($this->settings->get("{$prefix}.balance_unit") ?? 'cedis') === 'pesewas'
            ? (int) $raw
            : (int) round(((float) $raw) * 100);
    }

    public function thresholdPesewas(string $prefix = 'delivery'): int
    {
        $prefix = rtrim($prefix, '.');

        return (int) ($this->settings->get("{$prefix}.balance_threshold_pesewas") ?? 5000_00);   /* GHS 5,000 */
    }

    public function isLow(string $prefix = 'delivery'): bool
    {
        $balance = $this->balancePesewas($prefix);

        return $balance !== null && $balance < $this->thresholdPesewas($prefix);
    }
}
