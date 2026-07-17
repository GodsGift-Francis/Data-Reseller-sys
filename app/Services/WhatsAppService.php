<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Meta WhatsApp Cloud API.
 *
 * Note the 24-hour rule: outside a 24-hour window opened by the customer, only
 * an approved template may be sent. Free-text marketing outside that window is
 * silently dropped by Meta and repeated attempts get the number rate-limited, so
 * campaign sends must go through sendTemplate(), not sendText().
 */
class WhatsAppService
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function sendText(string $to, string $body): ?Response
    {
        return $this->post([
            'messaging_product' => 'whatsapp',
            'to' => $this->digits($to),
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $body],
        ]);
    }

    /** Interactive lists beat typing a number on a phone keyboard. */
    public function sendList(string $to, string $body, string $buttonText, array $rows): ?Response
    {
        return $this->post([
            'messaging_product' => 'whatsapp',
            'to' => $this->digits($to),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => ['text' => $body],
                'action' => [
                    'button' => $buttonText,
                    'sections' => [[
                        'title' => 'Bundles',
                        /* Meta hard-caps a list at 10 rows. Slice, or the whole send 400s. */
                        'rows' => array_slice($rows, 0, 10),
                    ]],
                ],
            ],
        ]);
    }

    public function sendTemplate(string $to, string $template, array $params = [], string $lang = 'en'): ?Response
    {
        return $this->post([
            'messaging_product' => 'whatsapp',
            'to' => $this->digits($to),
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => ['code' => $lang],
                'components' => $params === [] ? [] : [[
                    'type' => 'body',
                    'parameters' => array_map(
                        fn ($p) => ['type' => 'text', 'text' => (string) $p],
                        $params,
                    ),
                ]],
            ],
        ]);
    }

    private function post(array $payload): ?Response
    {
        $phoneId = $this->settings->get('whatsapp.phone_number_id') ?: config('services.whatsapp.phone_number_id');
        $token = $this->settings->get('whatsapp.access_token') ?: config('services.whatsapp.token');

        if (! $phoneId || ! $token) {
            Log::warning('WhatsApp send skipped: not configured');

            return null;
        }

        $response = Http::withToken($token)
            ->acceptJson()
            ->post("https://graph.facebook.com/v21.0/{$phoneId}/messages", $payload);

        if ($response->failed()) {
            Log::error('WhatsApp send failed', [
                'status' => $response->status(),
                'body' => $response->json(),
            ]);
        }

        return $response;
    }

    private function digits(string $msisdn): string
    {
        return ltrim(preg_replace('/\D+/', '', $msisdn) ?? '', '+');
    }
}
