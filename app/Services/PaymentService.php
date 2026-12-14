<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;

/**
 * Paystack, because it is what Ghanaian mobile money actually runs through
 * (MTN MoMo, Telecel Cash, AirtelTigo Money) with one integration.
 *
 * The amount sent upstream is the pesewa integer we already hold. No float ever
 * crosses this boundary, so what is charged is exactly what was quoted.
 */
class PaymentService
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function isConfigured(): bool
    {
        return trim($this->secretKey()) !== '';
    }

    /** Require test Paystack keys with Korba sandbox and live keys with production. */
    public function matchesKorbaEnvironment(string $korbaEnvironment): bool
    {
        $requiredPrefix = match ($korbaEnvironment) {
            'sandbox' => 'sk_test_',
            'production' => 'sk_live_',
            default => null,
        };

        return $requiredPrefix !== null && str_starts_with(trim($this->secretKey()), $requiredPrefix);
    }

    /** Require Paystack test keys with a supplier sandbox and live keys with a live supplier key. */
    public function matchesDataSiteBuilderEnvironment(string $environment): bool
    {
        $requiredPrefix = match ($environment) {
            'test' => 'sk_test_',
            'live' => 'sk_live_',
            default => null,
        };

        return $requiredPrefix !== null && str_starts_with(trim($this->secretKey()), $requiredPrefix);
    }

    /** @return array{authorization_url: string, access_code: string, reference: string} */
    public function initialise(Order $order, string $callbackUrl): array
    {
        $response = Http::withToken($this->secretKey())
            ->acceptJson()
            ->post('https://api.paystack.co/transaction/initialize', [
                'amount' => $order->selling_price_pesewas,   // Paystack takes the minor unit
                'currency' => 'GHS',
                'email' => $order->customer->email ?: $this->placeholderEmail($order),
                'reference' => $order->reference,
                'callback_url' => $callbackUrl,
                'metadata' => [
                    'order_id' => $order->id,
                    'recipient' => $order->recipient_msisdn,
                    'channel' => $order->channel->value,
                ],
            ])
            ->throw()
            ->json();

        return $response['data'];
    }

    /** Never trust the browser redirect. Confirm the amount with Paystack itself. */
    public function verify(string $reference): array
    {
        return Http::withToken($this->secretKey())
            ->acceptJson()
            ->get("https://api.paystack.co/transaction/verify/{$reference}")
            ->throw()
            ->json('data');
    }

    public function isValidWebhookSignature(string $payload, ?string $signature, ?string $timestampedSignature = null): bool
    {
        return $this->isValidLegacyWebhookSignature($payload, $signature)
            || $this->isValidTimestampedWebhookSignature($payload, $timestampedSignature);
    }

    private function isValidLegacyWebhookSignature(string $payload, ?string $signature): bool
    {
        $secret = $this->secretKey();

        if ($secret === '' || $signature === null || ! preg_match('/^[a-f0-9]{128}$/i', $signature)) {
            return false;
        }

        return hash_equals(
            hash_hmac('sha512', $payload, $secret),
            $signature,
        );
    }

    /** Paystack's current timestamped webhook signature, introduced alongside the legacy header. */
    private function isValidTimestampedWebhookSignature(string $payload, ?string $header): bool
    {
        $secrets = $this->webhookSecrets();

        if ($header === null || $secrets === []) {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);

            if ($key === 't') {
                if ($timestamp !== null || $value === null || ! ctype_digit($value)) {
                    return false;
                }

                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== null) {
                [$keyId, $hex] = array_pad(explode(':', $value, 2), 2, null);

                if ($keyId !== null && $hex !== null) {
                    $signatures[] = $hex;
                }
            }
        }

        if ($timestamp === null || abs(time() - $timestamp) > 300 || $signatures === []) {
            return false;
        }

        $signedPayload = $timestamp . '.' . $payload;

        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha512', $signedPayload, $secret);

            foreach ($signatures as $signature) {
                if (preg_match('/^[a-f0-9]{128}$/i', $signature) && hash_equals($expected, $signature)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function webhookSecrets(): array
    {
        $configured = $this->settings->get('payments.paystack_webhook_secret')
            ?: config('services.paystack.webhook_secret');

        if (! is_string($configured) || trim($configured) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $configured))));
    }

    private function secretKey(): string
    {
        return (string) ($this->settings->get('payments.paystack_secret') ?: config('services.paystack.secret'));
    }

    /** Paystack requires an email. A customer who bought over USSD has none. */
    private function placeholderEmail(Order $order): string
    {
        return 'customer+' . ltrim($order->customer->msisdn, '+') . '@datari.app';
    }
}
