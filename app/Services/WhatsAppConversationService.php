<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OrderChannel;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;

/**
 * The WhatsApp transport. It knows how to receive and send; it does not know how
 * to sell. The selling is OrderingFlow, shared with USSD.
 */
class WhatsAppConversationService
{
    public function __construct(
        private readonly WhatsAppService $whatsapp,
        private readonly OrderingFlow $flow,
    ) {
    }

    public function handleInbound(string $waId, string $text, ?string $waMessageId = null): void
    {
        $conversation = WhatsAppConversation::firstOrCreate(['wa_id' => $waId]);

        /* Meta retries webhooks hard. Without this, one message becomes three orders. */
        if ($waMessageId && WhatsAppMessage::where('wa_message_id', $waMessageId)->exists()) {
            return;
        }

        WhatsAppMessage::create([
            'whatsapp_conversation_id' => $conversation->id,
            'wa_message_id' => $waMessageId,
            'direction' => 'inbound',
            'body' => $text,
        ]);

        $conversation->update(['last_message_at' => now()]);

        $result = $this->flow->advance(
            $conversation->context ?? [],
            $text,
            $waId,
            OrderChannel::Whatsapp,
        );

        $conversation->update([
            'context' => $result['state'] ?: null,
            'state' => $result['state']['step'] ?? 'idle',
        ]);

        $this->reply($conversation, $result['reply']);
    }

    public function reply(WhatsAppConversation $conversation, string $body): void
    {
        $this->whatsapp->sendText($conversation->wa_id, $body);

        WhatsAppMessage::create([
            'whatsapp_conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'body' => $body,
        ]);
    }
}
