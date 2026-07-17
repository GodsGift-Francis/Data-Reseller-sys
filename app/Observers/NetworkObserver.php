<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Network;
use Illuminate\Support\Facades\Cache;

/**
 * Network::forMsisdn caches the routing table for a day. Without this, adding a
 * new prefix (the NCA does allocate them) would leave numbers unroutable for up
 * to 24 hours, and the symptom would look like a broken WhatsApp bot.
 */
class NetworkObserver
{
    public function saved(Network $network): void
    {
        Cache::forget('networks:active');
    }

    public function deleted(Network $network): void
    {
        Cache::forget('networks:active');
    }
}
