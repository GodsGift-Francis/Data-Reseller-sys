<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\HandleWhatsAppMessageJob;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    /** Meta's one-time subscription handshake. */
    public function verify(Request $request, SettingsService $settings): Response
    {
        $expected = $settings->get('whatsapp.verify_token') ?: config('services.whatsapp.verify_token');

        if ($request->query('hub_mode') === 'subscribe'
            && $request->query('hub_verify_token') === $expected) {
            return response((string) $request->query('hub_challenge'), 200);
        }

        return response('Forbidden', 403);
    }

    /**
     * Meta expects a 200 within seconds or it retries, and a retry storm turns one
     * customer message into many. So: acknowledge immediately, do the work on the
     * queue. The job is idempotent on wa_message_id in case a retry gets through.
     */
    public function handle(Request $request): Response
    {
        foreach ($request->json('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                foreach ($change['value']['messages'] ?? [] as $message) {
                    $text = $message['text']['body']
                        ?? $message['interactive']['list_reply']['id']
                        ?? $message['interactive']['button_reply']['id']
                        ?? null;

                    if ($text === null) {
                        continue;   /* image, sticker, reaction: nothing to act on */
                    }

                    HandleWhatsAppMessageJob::dispatch(
                        waId: (string) $message['from'],
                        text: (string) $text,
                        waMessageId: $message['id'] ?? null,
                    );
                }
            }
        }

        return response('OK', 200);
    }
}
