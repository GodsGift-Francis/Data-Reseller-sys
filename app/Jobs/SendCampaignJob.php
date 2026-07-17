<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\Customer;
use App\Services\WhatsAppService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp marketing outside a 24-hour customer-initiated window MUST use an
 * approved template. Free text is dropped by Meta and repeated attempts get the
 * business number flagged, which is an existential risk for a business whose
 * whole sales channel is that number. So this job refuses to send without one.
 *
 * Sends are chunked and throttled. Meta's tier limits start at 250 unique
 * recipients per day for an unverified number.
 */
class SendCampaignJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public function __construct(public readonly int $campaignId)
    {
        $this->onQueue('campaigns');
    }

    public function handle(WhatsAppService $whatsapp): void
    {
        $campaign = Campaign::find($this->campaignId);

        if (! $campaign || $campaign->status === 'sending' || $campaign->status === 'sent') {
            return;
        }

        if ($campaign->channel === 'whatsapp' && blank($campaign->template_name)) {
            $campaign->update(['status' => 'failed']);
            Log::error('Campaign has no approved WhatsApp template', ['campaign' => $campaign->id]);

            return;
        }

        $campaign->update([
            'status' => 'sending',
            'recipients_count' => $campaign->audienceQuery()->count(),
            'sent_count' => 0,
            'failed_count' => 0,
        ]);

        $sent = 0;
        $failed = 0;

        $campaign->audienceQuery()->chunkById(100, function ($customers) use ($campaign, $whatsapp, &$sent, &$failed) {
            foreach ($customers as $customer) {
                /** @var Customer $customer */
                $response = $whatsapp->sendTemplate(
                    $customer->msisdn,
                    $campaign->template_name,
                    [$customer->name ?: 'there'],
                );

                $response && $response->successful() ? $sent++ : $failed++;

                usleep(200_000);   /* 5 per second. Slow enough not to trip Meta's limiter. */
            }

            /* Counters are flushed once per chunk, not once per message. Two writes
               per hundred recipients rather than two hundred, and the owner still
               sees live progress. */
            $campaign->update(['sent_count' => $sent, 'failed_count' => $failed]);
        });

        $campaign->update(['status' => 'sent', 'sent_at' => now(), 'sent_count' => $sent, 'failed_count' => $failed]);
    }
}
