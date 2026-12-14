<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Contracts\DataProvider;
use App\Exceptions\DeliveryException;
use App\Models\Order;
use App\Services\MsisdnService;
use App\Services\SettingsService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Configuration-driven adapter for simple HTTP suppliers. This is not a universal
 * Ghana provider adapter: HMAC signing, network-specific payloads, asynchronous
 * submission/status, idempotency and reconciliation require provider-specific work.
 *
 * Basic field mapping comes from Settings. The settings live under a prefix
 * (default "delivery"), which is what lets
 * a second, fallback provider exist under "delivery.secondary" using this same code.
 *
 * Field mapping (Settings > Delivery), each key relative to the prefix:
 *   endpoint          https://api.reseller.com/v1/data
 *   auth_type         bearer | api_key | none
 *   auth_token        the secret (stored encrypted)
 *   auth_header       X-API-Key    (api_key only)
 *   field_msisdn      recipient
 *   field_bundle      plan_code
 *   field_amount      amount        (optional)
 *   field_reference   reference     (optional)
 *   amount_unit       pesewas | cedis
 *   number_format     local | e164
 *   success_path      status        (dot path in the response)
 *   success_value     success
 *   reference_path    data.trans_id (dot path, optional)
 *
 * The per-bundle upstream code lives on the product as provider_code.
 */
class HttpDataProvider implements DataProvider
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly MsisdnService $msisdns,
        private readonly string $prefix = 'delivery',
    ) {}

    /** Read a setting under this provider's prefix. */
    private function conf(string $key, mixed $default = null): mixed
    {
        return $this->settings->get($this->prefix.'.'.$key, $default);
    }

    /**
     * The request this provider would send for an order. Public so the delivery:test
     * harness can show it in dry mode without spending a bundle.
     *
     * @return array{endpoint: string, payload: array, headers: array}
     */
    public function buildRequest(Order $order): array
    {
        $product = $order->product;

        $amount = (int) $order->base_price_pesewas;
        if ($this->conf('amount_unit', 'pesewas') === 'cedis') {
            $amount = $amount / 100;
        }

        $payload = array_filter([
            (string) $this->conf('field_msisdn', 'recipient') => $this->formatNumber($order->recipient_msisdn),
            (string) $this->conf('field_bundle', 'plan') => $product->provider_code,
            (string) $this->conf('field_amount', 'amount') => $amount,
            (string) $this->conf('field_reference', 'reference') => $order->reference,
        ], fn ($v, $key) => $key !== '' && $v !== null && $v !== '', ARRAY_FILTER_USE_BOTH);

        $headers = match ($this->conf('auth_type', 'bearer')) {
            'bearer' => ['Authorization' => 'Bearer '.$this->maskFor('preview')],
            'api_key' => [(string) $this->conf('auth_header', 'X-API-Key') => $this->maskFor('preview')],
            default => [],
        };

        return [
            'endpoint' => (string) $this->conf('endpoint', ''),
            'payload' => $payload,
            'headers' => $headers,
        ];
    }

    public function deliver(Order $order): array
    {
        $endpoint = (string) $this->conf('endpoint', '');

        if ($endpoint === '') {
            throw new DeliveryException('No delivery endpoint configured for '.$this->prefix.'.', permanent: true);
        }

        if (blank($order->product->provider_code)) {
            /* The bundle exists in our catalogue but has no upstream code, so the
               provider cannot possibly know what to send. Retrying will not help. */
            throw new DeliveryException(
                "Bundle {$order->product->sku} has no provider code set.",
                permanent: true,
            );
        }

        if (filled($this->conf('field_amount', 'amount')) && $order->base_price_pesewas <= 0) {
            throw new DeliveryException('Supplier cost is missing. No request sent.', permanent: true);
        }

        $request = $this->buildRequest($order);

        // No automatic POST retry: a timeout does not prove the purchase failed.
        $client = Http::acceptJson()->timeout(45);

        $client = match ($this->conf('auth_type', 'bearer')) {
            'bearer' => $client->withToken((string) $this->conf('auth_token')),
            'api_key' => $client->withHeaders([
                (string) $this->conf('auth_header', 'X-API-Key') => (string) $this->conf('auth_token'),
            ]),
            default => $client,
        };

        $response = $client->post($endpoint, $request['payload']);
        $body = $response->json() ?? [];

        Log::info('Delivery attempt', [
            'provider' => $this->prefix,
            'order' => $order->reference,
            'status' => $response->status(),
        ]);

        // Generic HTTP codes do not prove whether a purchase was accepted. A
        // supplier-specific adapter must interpret duplicate/rate-limit responses.
        if ($response->failed()) {
            return ['state' => 'unknown', 'success' => false, 'reference' => null,
                'message' => 'Supplier HTTP response needs reconciliation: '.$response->status()];
        }

        $actual = Arr::get($body, (string) $this->conf('success_path', 'status'));
        $successValue = (string) $this->conf('success_value', 'success');

        $succeeded = is_bool($actual)
            ? $actual
            : strcasecmp((string) $actual, $successValue) === 0;

        if (! $succeeded) {
            return ['state' => 'unknown', 'success' => false, 'reference' => null, 'message' => 'Supplier response needs contract-specific verification.'];
        }

        return [
            'state' => 'accepted',
            'success' => false,
            'reference' => (string) Arr::get($body, (string) $this->conf('reference_path', 'reference'), ''),
            'message' => 'Supplier accepted the request; final delivery has not been verified.',
        ];
    }

    public function name(): string
    {
        return (string) ($this->conf('provider_name') ?: $this->prefix);
    }

    private function maskFor(string $context): string
    {
        $token = (string) $this->conf('auth_token');

        return $token === '' ? '(not set)' : str_repeat('*', 8).substr($token, -4);
    }

    /**
     * Most Ghanaian reseller APIs want the local 0244... form, a few want E.164.
     * We store E.164 because it is unambiguous, and convert at the boundary.
     */
    private function formatNumber(string $e164): string
    {
        return $this->conf('number_format', 'local') === 'e164'
            ? $e164
            : $this->msisdns->toLocal($e164);
    }
}
