<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Services\SettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Read-only Data Site Builder API access. This client cannot place orders. */
class DataSiteBuilderReadOnlyClient
{
    private const BASE_URL = 'https://www.datasitebuilder.store/api/';

    public function __construct(private readonly SettingsService $settings) {}

    public function hasApiKey(): bool
    {
        return filled($this->apiKey());
    }

    /** Return a label only; never return or log the credential itself. */
    public function keyMode(): string
    {
        $key = $this->apiKey();

        return match (true) {
            str_starts_with($key, 'rd_test_') => 'test',
            str_starts_with($key, 'rd_live_') => 'live',
            $key === '' => 'missing',
            default => 'unrecognized',
        };
    }

    /**
     * Read the account's full, purchasable bundle catalogue, including provider IDs.
     * This sends GET only; it never queries the wallet or submits an order.
     *
     * @return array{http_status: int, body: array|null}
     */
    public function catalog(?string $network = null, ?string $type = null): array
    {
        if (! $this->hasApiKey()) {
            throw new RuntimeException('Data Site Builder API key is not configured.');
        }

        $query = array_filter([
            'network' => $network,
            'type' => $type,
        ], fn (?string $value): bool => $value !== null);

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-API-KEY' => $this->apiKey()])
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

    private function apiKey(): string
    {
        /* Keep reading the prior setting during this rename so the owner does not
           need to expose or re-enter the existing encrypted credential. */
        return trim((string) (
            $this->settings->get('datasitebuilder.api_key')
            ?: $this->settings->get('remadata.api_key', '')
        ));
    }
}
