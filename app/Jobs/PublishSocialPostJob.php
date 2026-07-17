<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialPost;
use App\Services\SettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Publishing goes through n8n rather than being coded per platform. Facebook,
 * Instagram, TikTok and X each have their own auth, review process and breaking
 * changes. n8n absorbs that churn, and this app sends one webhook.
 */
class PublishSocialPostJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120, 600];

    public function __construct(public readonly int $socialPostId)
    {
    }

    public function handle(SettingsService $settings): void
    {
        $post = SocialPost::with(['contentPiece', 'banner'])->find($this->socialPostId);

        if (! $post || $post->status === 'published') {
            return;
        }

        $webhook = $settings->get('social.n8n_webhook') ?: config('services.n8n.webhook');

        if (! $webhook) {
            $post->update(['status' => 'failed', 'error' => 'No n8n webhook configured.']);

            return;
        }

        try {
            Http::timeout(30)->post($webhook, [
                'platform' => $post->platform,
                'caption' => $post->contentPiece?->body,
                'image_url' => $post->banner?->url(),
                'post_id' => $post->id,
            ])->throw();

            $post->update(['status' => 'published', 'published_at' => now(), 'error' => null]);
        } catch (Throwable $e) {
            $post->update(['status' => 'failed', 'error' => $e->getMessage()]);

            throw $e;
        }
    }
}
