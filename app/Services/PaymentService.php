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
    public function __construct(private readonly SettingsService $settings) {}

    /** @return array{authorization_url: string, access_code: string, reference: string} */
    public function initialise(Order $order, string $callbackUrl): array
    {
        $response = Http::withToken($this->secretKey())
            ->acceptJson()
            ->timeout(15)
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

    /**
     * Trigger a direct Ghana Mobile Money PIN prompt via Paystack's Charge API.
     * Ideal for USSD sessions where buyers cannot tap a browser checkout URL.
     *
     * @return array{status: string, reference: string, display_text: string}
     */
    public function chargeMobileMoney(Order $order, string $payerMsisdn, string $networkCode): array
    {
        $provider = match (strtolower($networkCode)) {
            'mtn' => 'mtn',
            'telecel', 'vodafone', 'vod' => 'vod',
            'airteltigo', 'at', 'tgo', 'atl' => 'atl',   /* Paystack Ghana code is atl, not tgo */
            default => 'mtn',
        };

        $localPhone = app(MsisdnService::class)->toLocal($payerMsisdn);

        $response = Http::withToken($this->secretKey())
            ->acceptJson()
            ->timeout(20)
            ->post('https://api.paystack.co/charge', [
                'amount' => $order->selling_price_pesewas,
                'currency' => 'GHS',
                'email' => $order->customer->email ?: $this->placeholderEmail($order),
                'reference' => $order->reference,
                'mobile_money' => [
                    'phone' => $localPhone,
                    'provider' => $provider,
                ],
                'metadata' => [
                    'order_id' => $order->id,
                    'recipient' => $order->recipient_msisdn,
                    'payer' => $payerMsisdn,
                    'channel' => $order->channel->value,
                ],
            ])
            ->throw()
            ->json('data', []);

        $status = (string) ($response['status'] ?? 'pending');

        /* Branch on status: an immediately-successful charge must not tell
           the buyer to approve a prompt that already completed (Sprint 2
           test-drill finding). Provider text is only for pending states. */
        $displayText = match ($status) {
            'success' => 'Payment successful.',
            'failed', 'abandoned', 'reversed' => 'Payment failed. Please try again.',
            default => (string) ($response['display_text'] ?? 'Check your phone to approve the Mobile Money prompt.'),
        };

        return [
            'status' => $status,
            'reference' => (string) ($response['reference'] ?? $order->reference),
            'display_text' => $displayText,
        ];
    }

    /** Never trust the browser redirect. Confirm the amount with Paystack itself. */
    public function verify(string $reference): array
    {
        return Http::withToken($this->secretKey())
            ->acceptJson()
            ->timeout(15)
            ->get("https://api.paystack.co/transaction/verify/{$reference}")
            ->throw()
            ->json('data');
    }

    public function isValidWebhookSignature(string $payload, ?string $signature): bool
    {
        if ($signature === null || $signature === '') {
            return false;
        }

        return hash_equals(
            hash_hmac('sha512', $payload, $this->secretKey()),
            $signature,
        );
    }

    private function secretKey(): string
    {
        return (string) ($this->settings->get('payments.paystack_secret') ?: config('services.paystack.secret'));
    }

    /** Paystack requires an email. A customer who bought over USSD has none. */
    private function placeholderEmail(Order $order): string
    {
        return 'customer+'.ltrim($order->customer->msisdn, '+').'@datari.app';
    }
}
