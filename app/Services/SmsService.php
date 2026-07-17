<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Arkesel, because it is the cheapest reliable Ghanaian sender ID route and takes
 * a plain GET.
 *
 * SMS exists here for one reason: WhatsApp is not universal and a customer who
 * has paid deserves to hear what happened on a channel that always arrives. Every
 * delivery, failure and refund sends one. It costs a few pesewas and removes most
 * "did it go through" messages, which cost far more in your time.
 */
class SmsService
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function send(string $msisdn, string $message): bool
    {
        $key = $this->settings->get('sms.api_key') ?: config('services.arkesel.key');

        if (! $key) {
            Log::info('SMS skipped: not configured', ['to' => $msisdn]);

            return false;
        }

        $response = Http::timeout(20)->get('https://sms.arkesel.com/sms/api', [
            'action' => 'send-sms',
            'api_key' => $key,
            'to' => ltrim(preg_replace('/\D+/', '', $msisdn) ?? '', '+'),
            'from' => $this->settings->get('sms.sender_id', 'Datari'),
            'sms' => $message,
        ]);

        if ($response->failed() || ($response->json('code') !== 'ok' && $response->json('status') !== 'success')) {
            Log::warning('SMS send failed', ['to' => $msisdn, 'body' => $response->json()]);

            return false;
        }

        return true;
    }
}
