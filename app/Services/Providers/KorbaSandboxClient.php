<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Models\Order;
use App\Services\MsisdnService;
use App\Services\SettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * Provider evaluation client, deliberately not bound to DataProvider. All purchase
 * requests are previews. Only the documented catalog/status lookups can be sent.
 */
class KorbaSandboxClient
{
    private const BASE_URL = 'https://testxchange.korba365.com/api/v1.0/';

    private const NETWORKS = [
        'mtn' => ['lookup' => 'get_mtndata_product_id/', 'purchase' => 'mtn_data_topup/', 'field' => 'product_id'],
        'mtn_fibre' => ['lookup' => 'get_mtnfibre_product_id/', 'purchase' => 'mtn_fibre_topup/', 'field' => 'product_id'],
        'telecel' => ['lookup' => 'get_vodafonedata_product_id/', 'purchase' => 'vodafone_data_topup/', 'field' => 'bundle_id'],
        'airteltigo' => ['lookup' => 'get_airteltigodata_product_id/', 'purchase' => 'airteltigo_data_topup/', 'field' => 'product_id'],
        'glo' => ['lookup' => 'new_glo_data_get_bundle_types/', 'purchase' => 'new_glo_data_purchase/', 'field' => 'bundle_id'],
    ];

    public function __construct(
        private readonly KorbaSigner $signer,
        private readonly MsisdnService $numbers,
        private readonly SettingsService $settings,
    ) {}

    public function purchasePreview(Order $order): array
    {
        $order->loadMissing('product.network');
        $mapping = $this->network($order->product->network->code);
        $number = $this->numbers->normalise($order->recipient_msisdn);
        if ($this->environment() !== 'sandbox') {
            throw new InvalidArgumentException('The request preview only supports Korba sandbox.');
        }
        $callback = (string) ($this->settings->get('korba.callback_url') ?: config('korba.callback_url') ?: route('webhooks.korba', [], true));
        $url = parse_url($callback);
        if ($number === '' || blank($order->reference) || blank($order->product->provider_code) || $order->base_price_pesewas <= 0) {
            throw new InvalidArgumentException('Preview requires a valid recipient, stable reference, supplier code and positive supplier cost.');
        }
        if (! filter_var($callback, FILTER_VALIDATE_URL) || ($url['scheme'] ?? '') !== 'https'
            || in_array(strtolower($url['host'] ?? ''), ['localhost', '127.0.0.1', '::1'], true)
            || isset($url['user']) || isset($url['pass'])) {
            throw new InvalidArgumentException('Preview requires a public HTTPS callback URL. Set APP_URL to the deployed HTTPS domain or configure an owner override.');
        }
        $cost = (int) $order->base_price_pesewas;

        return [
            'preview_only' => true,
            'submission_enabled' => false,
            'method' => 'POST',
            'url' => self::BASE_URL.$mapping['purchase'],
            'headers' => ['Authorization' => '[redacted HMAC credentials/signature]', 'Content-Type' => 'application/json'],
            'payload' => [
                'client_id' => $this->clientId(),
                'customer_number' => $this->numbers->toLocal($number),
                'amount' => intdiv($cost, 100).'.'.str_pad((string) ($cost % 100), 2, '0', STR_PAD_LEFT),
                'transaction_id' => $order->reference,
                'callback_url' => $callback,
                $mapping['field'] => (string) $order->product->provider_code,
            ],
            'blockers' => [
                'Supplier product mapping and current price must be verified against an account catalog.',
                'Confirm data-specific callback authentication and final delivery-status semantics.',
                'This evaluation client cannot submit a purchase or update an order.',
            ],
        ];
    }

    public function lookupBundles(string $network): array
    {
        return $this->lookup($this->network($network)['lookup'], ['client_id' => $this->clientId()]);
    }

    public function lookupTransaction(string $reference): array
    {
        if (trim($reference) === '' || strlen($reference) > 100) {
            throw new InvalidArgumentException('A valid client transaction reference is required.');
        }

        // Return evidence only. A transaction success flag is not yet established
        // as proof of data fulfillment and must not modify the order's state.
        return $this->lookup('transaction_status/', ['client_id' => $this->clientId(), 'transaction_id' => $reference]);
    }

    private function lookup(string $path, array $payload): array
    {
        if (config('korba.sandbox_enabled') !== true) {
            throw new RuntimeException('Korba sandbox lookups are disabled. Configure sandbox access explicitly first.');
        }
        if ($this->environment() !== 'sandbox') {
            throw new RuntimeException('Korba evaluation lookups are limited to sandbox.');
        }
        $clientKey = $this->settingOrConfig('client_key');
        $secretKey = $this->settingOrConfig('secret_key');
        if ($clientKey === '' || $secretKey === '') {
            throw new RuntimeException('Korba sandbox credentials are not configured.');
        }
        $authorization = $this->signer->authorization($payload, $clientKey, $secretKey);
        try {
            $response = Http::acceptJson()->asJson()->withHeaders(['Authorization' => $authorization])
                ->withoutRedirecting()->timeout(20)->post(self::BASE_URL.$path, $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Korba sandbox lookup connection failed; no purchase was attempted.');
        }
        // Do not log response bodies/credentials or treat an HTTP-200 error as success.
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Korba sandbox lookup did not return a successful JSON response.');
        }

        return ['evidence_only' => true, 'order_updated' => false, 'body' => $response->json()];
    }

    private function network(string $network): array
    {
        return self::NETWORKS[$network] ?? throw new InvalidArgumentException('Unsupported launch network for Korba evaluation.');
    }

    private function clientId(): int
    {
        $id = filter_var($this->settingOrConfig('client_id'), FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new InvalidArgumentException('A valid Korba sandbox client ID is required.');
        }

        return $id;
    }

    private function environment(): string
    {
        return (string) ($this->settings->get('korba.environment') ?: config('korba.environment', 'sandbox'));
    }

    private function settingOrConfig(string $key): string
    {
        return (string) ($this->settings->get('korba.'.$key) ?: config('korba.'.$key, ''));
    }
}
