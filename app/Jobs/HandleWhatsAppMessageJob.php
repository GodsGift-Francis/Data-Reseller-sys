<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\WhatsAppConversationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class HandleWhatsAppMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly string $waId,
        public readonly string $text,
        public readonly ?string $waMessageId = null,
    ) {
    }

    public function handle(WhatsAppConversationService $conversations): void
    {
        $conversations->handleInbound($this->waId, $this->text, $this->waMessageId);
    }
}
