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
 * A configuration-driven provider, because Ghana's data reseller APIs are all the
 * same shape wearing different clothes: POST a number, a bundle code and an amount
 * to an endpoint, with a bearer token or an API-key header, and read a status back.
 *
 * Rather than hardcode one vendor and rewrite this class when you switch, the
 * endpoint, auth, field names and success condition all come from Settings. When
 * you sign with a reseller you fill in a form, you do not open an editor.
 *
 * The mapping you set in Settings > Delivery:
 *   delivery.endpoint          https://api.reseller.com/v1/data
 *   delivery.auth_type         bearer | api_key | none
 *   delivery.auth_token        the secret (stored encrypted)
 *   delivery.auth_header       X-API-Key    (api_key only)
 *   delivery.field_msisdn      recipient
 *   delivery.field_bundle      plan_code
 *   delivery.field_amount      amount        (optional)
 *   delivery.field_reference   reference     (optional)
 *   delivery.amount_unit       pesewas | cedis
 *   delivery.success_path      status        (dot path in the response)
 *   delivery.success_value     success
 *   delivery.reference_path    data.trans_id (dot path, optional)
 *
 * The per-bundle upstream code goes on the product as `provider_code`.
 */
class HttpDataProvider implements DataProvider
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly MsisdnService $msisdns,
    ) {
    }

    public function deliver(Order $order): array
    {
        $endpoint = (string) $this->settings->get('delivery.endpoint');

        if ($endpoint === '') {
            throw new DeliveryException('No delivery endpoint configured.', permanent: true);
        }

        $product = $order->product;

        if (blank($product->provider_code)) {
            /* The bundle exists in our catalogue but has no upstream code, so the
               provider cannot possibly know what to send. Retrying will not help. */
            throw new DeliveryException(
                "Bundle {$product->sku} has no provider code set.",
                permanent: true,
            );
        }

        $amount = (int) $order->selling_price_pesewas;

        if ($this->settings->get('delivery.amount_unit', 'pesewas') === 'cedis') {
            $amount = $amount / 100;
        }

        $payload = array_filter([
            (string) $this->settings->get('delivery.field_msisdn', 'recipient')
                => $this->formatNumber($order->recipient_msisdn),
            (string) $this->settings->get('delivery.field_bundle', 'plan')
                => $product->provider_code,
            (string) $this->settings->get('delivery.field_amount', 'amount') => $amount,
            (string) $this->settings->get('delivery.field_reference', 'reference')
                => $order->reference,
        ], fn ($v) => $v !== null && $v !== '');

        $request = Http::acceptJson()->timeout(45)->retry(2, 2000, throw: false);

        $request = match ($this->settings->get('delivery.auth_type', 'bearer')) {
            'bearer' => $request->withToken((string) $this->settings->get('delivery.auth_token')),
            'api_key' => $request->withHeaders([
                (string) $this->settings->get('delivery.auth_header', 'X-API-Key')
                    => (string) $this->settings->get('delivery.auth_token'),
            ]),
            default => $request,
        };

        $response = $request->post($endpoint, $payload);

        $body = $response->json() ?? [];

        Log::info('Delivery attempt', [
            'order' => $order->reference,
            'status' => $response->status(),
            'body' => $body,
        ]);

        /* A 4xx means the upstream understood us and said no. Retrying an
           understood refusal just burns time and, if it is a duplicate-send guard,
           risks a double load. 5xx and timeouts are transient and worth a retry. */
        if ($response->clientError()) {
            throw new DeliveryException(
                'Provider rejected the order: ' . $response->body(),
                permanent: true,
            );
        }

        if ($response->failed()) {
            throw new DeliveryException('Provider unavailable: HTTP ' . $response->status());
        }

        $successPath = (string) $this->settings->get('delivery.success_path', 'status');
        $successValue = (string) $this->settings->get('delivery.success_value', 'success');

        $actual = Arr::get($body, $successPath);

        $succeeded = is_bool($actual)
            ? $actual
            : strcasecmp((string) $actual, $successValue) === 0;

        if (! $succeeded) {
            return [
                'success' => false,
                'reference' => null,
                'message' => 'Provider returned: ' . json_encode($body),
            ];
        }

        return [
            'success' => true,
            'reference' => (string) Arr::get($body, (string) $this->settings->get('delivery.reference_path', 'reference'), ''),
            'message' => null,
        ];
    }

    public function name(): string
    {
        return (string) ($this->settings->get('delivery.provider_name') ?: 'http');
    }

    /**
     * Most Ghanaian reseller APIs want the local 0244... form, a few want E.164.
     * We store E.164 because it is unambiguous, and convert at the boundary.
     */
    private function formatNumber(string $e164): string
    {
        return $this->settings->get('delivery.number_format', 'local') === 'e164'
            ? $e164
            : $this->msisdns->toLocal($e164);
    }
}
