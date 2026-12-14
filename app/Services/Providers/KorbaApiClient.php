<?php

declare(strict_types=1);

namespace App\Services\Providers;

use App\Services\SettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/** HMAC-authenticated Korba Xchange API access. Never retries purchase POSTs. */
class KorbaApiClient
{
    private const URLS = [
        'sandbox' => 'https://testxchange.korba365.com/api/v1.0/',
        'production' => 'https://xchange.korba365.com/api/v1.0/',
    ];

    private const CATALOG_PATHS = [
        'mtn' => 'get_mtndata_product_id/',
        'mtn_fibre' => 'get_mtnfibre_product_id/',
        'airteltigo' => 'get_airteltigodata_product_id/',
        'telecel' => 'get_vodafonedata_product_id/',
        'glo' => 'new_glo_data_get_bundle_types/',
    ];

    public function __construct(
        private readonly KorbaSigner $signer,
        private readonly SettingsService $settings,
    ) {}

    public function environment(): string
    {
        return (string) $this->value('environment', 'sandbox');
    }

    public function isConfigured(): bool
    {
        return $this->hasApiCredentials() && $this->hasPublicCallbackUrl();
    }

    /** Credentials permit read-only account lookups before a callback host exists. */
    public function hasApiCredentials(): bool
    {
        if (! isset(self::URLS[$this->environment()])) {
            return false;
        }

        if ($this->environment() === 'production' && ! (bool) config('korba.live_enabled', false)) {
            return false;
        }

        $clientId = filter_var($this->value('client_id'), FILTER_VALIDATE_INT);

        return $clientId !== false && $clientId > 0
            && filled($this->value('client_key'))
            && filled($this->value('secret_key'));
    }

    public function clientId(): int
    {
        $clientId = filter_var($this->value('client_id'), FILTER_VALIDATE_INT);

        if ($clientId === false || $clientId < 1) {
            throw new InvalidArgumentException('A valid Korba client ID is required.');
        }

        return $clientId;
    }

    public function callbackUrl(): string
    {
        return (string) ($this->value('callback_url') ?: route('webhooks.korba', [], true));
    }

    /** @return array{http_status: int, body: array|null} */
    public function post(string $path, array $payload): array
    {
        if (! $this->hasApiCredentials()) {
            throw new RuntimeException('Korba is not configured for the selected environment.');
        }

        $clientKey = (string) $this->value('client_key');
        $secretKey = (string) $this->value('secret_key');
        $authorization = $this->signer->authorization($payload, $clientKey, $secretKey);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['Authorization' => $authorization])
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(20)
                ->post(self::URLS[$this->environment()].ltrim($path, '/'), $payload);
        } catch (ConnectionException) {
            // A purchase could have reached Korba before the connection failed.
            // The caller must reconcile its stable transaction_id before any retry.
            throw new RuntimeException('Korba request outcome is uncertain; reconcile by transaction ID.');
        }

        $body = $response->json();

        return [
            'http_status' => $response->status(),
            'body' => is_array($body) ? $body : null,
        ];
    }

    public function lookupBundles(string $network): array
    {
        $path = self::CATALOG_PATHS[$network] ?? throw new InvalidArgumentException('Unsupported Korba catalog network.');

        return $this->post($path, ['client_id' => $this->clientId()]);
    }

    public function lookupStatus(string $transactionId): array
    {
        if (trim($transactionId) === '' || strlen($transactionId) > 100) {
            throw new InvalidArgumentException('A valid Korba transaction ID is required.');
        }

        return $this->post('transaction_status/', [
            'client_id' => $this->clientId(),
            'transaction_id' => $transactionId,
        ]);
    }

    /** Convert an exact GHS decimal response into pesewas; false means malformed. */
    public static function amountPesewas(mixed $amount): int|false
    {
        if (is_float($amount)) {
            $amount = number_format($amount, 2, '.', '');
        }

        if (! is_string($amount) && ! is_int($amount)) {
            return false;
        }

        $value = (string) $amount;

        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $matches)) {
            return false;
        }

        $cedis = filter_var($matches[1], FILTER_VALIDATE_INT);
        if ($cedis === false) {
            return false;
        }

        $pesewas = (int) str_pad($matches[2] ?? '', 2, '0');

        return ($cedis * 100) + $pesewas;
    }

    private function hasPublicCallbackUrl(): bool
    {
        $callback = $this->callbackUrl();
        $parts = parse_url($callback);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $isPublicIp = filter_var($host, FILTER_VALIDATE_IP) === false
            || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

        return filter_var($callback, FILTER_VALIDATE_URL) !== false
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && $host !== ''
            && ! in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            && ! str_ends_with($host, '.test')
            && ! str_ends_with($host, '.local')
            && ! str_ends_with($host, '.localhost')
            && ! str_ends_with($host, '.internal')
            && $isPublicIp
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }

    private function value(string $key, mixed $default = null): mixed
    {
        $stored = $this->settings->get('korba.'.$key);

        return filled($stored) ? $stored : config('korba.'.$key, $default);
    }
}
