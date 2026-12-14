<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Services\SettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Data Site Builder API access. Purchase requests are deliberately never retried. */
class DataSiteBuilderApiClient
{
    private const BASE_URL = 'https://www.datasitebuilder.store/api/';

    public function __construct(private readonly SettingsService $settings) {}

    public function hasApiKey(): bool
    {
        return filled($this->readOnlyApiKey());
    }

    /** Return a label only; never return or log the credential itself. */
    public function keyMode(): string
    {
        $key = $this->readOnlyApiKey();

        return match (true) {
            str_starts_with($key, 'rd_test_') => 'test',
            str_starts_with($key, 'rd_live_') => 'live',
            $key === '' => 'missing',
            default => 'unrecognized',
        };
    }

    public function environment(): string
    {
        return (string) $this->settings->get('datasitebuilder.environment', 'test');
    }

    /** A purchase is enabled only when the selected environment has its matching key. */
    public function isConfigured(): bool
    {
        $environment = $this->environment();
        $requiredMode = $environment === 'test' ? 'test' : ($environment === 'live' ? 'live' : 'invalid');
        $selectedMode = match (true) {
            str_starts_with($this->currentApiKey(), 'rd_test_') => 'test',
            str_starts_with($this->currentApiKey(), 'rd_live_') => 'live',
            default => 'missing',
        };

        return $requiredMode !== 'invalid'
            && $selectedMode === $requiredMode;
    }

    /**
     * Read the account's full, purchasable bundle catalogue, including provider IDs.
     * This sends GET only; it never queries the wallet or submits an order.
     *
     * @return array{http_status: int, body: array|null}
     */
    public function catalog(?string $network = null, ?string $type = null): array
    {
        $key = $this->readOnlyApiKey();
        if ($key === '') {
            throw new RuntimeException('Data Site Builder API key is not configured.');
        }

        $query = array_filter([
            'network' => $network,
            'type' => $type,
        ], fn (?string $value): bool => $value !== null);

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-API-KEY' => $key])
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(20)
                ->get(self::BASE_URL.'v1/catalogue', $query);
        } catch (ConnectionException) {
            throw new RuntimeException('Data Site Builder catalogue request could not connect. No purchase was submitted.');
        }

        $body = $response->json();

        return [
            'http_status' => $response->status(),
            'body' => is_array($body) ? $body : null,
        ];
    }

    /** Submit exactly once. A connection failure has an unknown supplier outcome. */
    public function buyData(array $payload): array
    {
        $key = $this->currentApiKey();
        if (! $this->isConfigured() || $key === '') {
            throw new RuntimeException('A matching Data Site Builder test or live key is not configured.');
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['X-API-KEY' => $key])
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(20)
                ->post(self::BASE_URL.'buy-data', $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('Data Site Builder purchase outcome is uncertain; reconcile by the client reference before any retry.');
        }

        $body = $response->json();

        return ['http_status' => $response->status(), 'body' => is_array($body) ? $body : null];
    }

    /** Poll a supplier reference returned by /api/buy-data. */
    public function orderStatus(string $reference): array
    {
        return $this->get('order-status/'.rawurlencode($reference));
    }

    /** Find a possibly accepted purchase when the first response was lost. */
    public function findByClientReference(string $reference): array
    {
        return $this->get('orders', ['ref_number' => $reference, 'per_page' => 20]);
    }

    private function get(string $path, array $query = []): array
    {
        $key = $this->currentApiKey();
        if (! $this->isConfigured() || $key === '') {
            throw new RuntimeException('A matching Data Site Builder test or live key is not configured.');
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-API-KEY' => $key])
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(20)
                ->get(self::BASE_URL.$path, $query);
        } catch (ConnectionException) {
            throw new RuntimeException('Data Site Builder status lookup could not connect.');
        }

        $body = $response->json();

        return ['http_status' => $response->status(), 'body' => is_array($body) ? $body : null];
    }

    private function currentApiKey(): string
    {
        $setting = $this->environment() === 'test'
            ? $this->settings->get('datasitebuilder.test_api_key')
            : $this->settings->get('datasitebuilder.live_api_key');

        if (filled($setting)) {
            return trim((string) $setting);
        }

        /* Keep the previously saved live key available without exposing it again. */
        $legacy = $this->legacyApiKey();
        $expected = $this->environment() === 'test' ? 'rd_test_' : 'rd_live_';

        return str_starts_with($legacy, $expected) ? $legacy : '';
    }

    private function readOnlyApiKey(): string
    {
        return $this->currentApiKey() ?: $this->legacyApiKey();
    }

    private function legacyApiKey(): string
    {
        return trim((string) (
            $this->settings->get('datasitebuilder.api_key')
            ?: $this->settings->get('remadata.api_key', '')
        ));
    }
}
