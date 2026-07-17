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
        return 'customer+' . ltrim($order->customer->msisdn, '+') . '@datari.app';
    }
}
