<?php

declare(strict_types=1);

namespace App\Services;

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
 */
class ProviderBalanceService
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    /** @return int|null  balance in pesewas, or null if it could not be read */
    public function balancePesewas(): ?int
    {
        $endpoint = (string) $this->settings->get('delivery.balance_endpoint', '');

        if ($endpoint === '') {
            return null;
        }

        $client = Http::acceptJson()->timeout(20);

        $client = match ($this->settings->get('delivery.auth_type', 'bearer')) {
            'bearer' => $client->withToken((string) $this->settings->get('delivery.auth_token')),
            'api_key' => $client->withHeaders([
                (string) $this->settings->get('delivery.auth_header', 'X-API-Key')
                    => (string) $this->settings->get('delivery.auth_token'),
            ]),
            default => $client,
        };

        $response = $client->get($endpoint);

        if ($response->failed()) {
            Log::warning('Could not read provider balance', ['status' => $response->status()]);

            return null;
        }

        $raw = Arr::get($response->json() ?? [], (string) $this->settings->get('delivery.balance_path', 'balance'));

        if ($raw === null || ! is_numeric($raw)) {
            return null;
        }

        return $this->settings->get('delivery.balance_unit', 'cedis') === 'pesewas'
            ? (int) $raw
            : (int) round(((float) $raw) * 100);
    }

    public function thresholdPesewas(): int
    {
        return (int) $this->settings->get('delivery.balance_threshold_pesewas', 5000_00);   /* GHS 5,000 */
    }

    public function isLow(): bool
    {
        $balance = $this->balancePesewas();

        return $balance !== null && $balance < $this->thresholdPesewas();
    }
}
