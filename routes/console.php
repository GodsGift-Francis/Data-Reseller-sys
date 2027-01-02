<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Jobs\PublishSocialPostJob;
use App\Jobs\SendCampaignJob;
use App\Models\Campaign;
use App\Models\Order;
use App\Models\SocialPost;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

/* Scheduled campaigns. Runs every minute; the queries are indexed and cheap. */
Schedule::call(function (): void {
    Campaign::where('status', 'draft')
        ->whereNotNull('scheduled_for')
        ->where('scheduled_for', '<=', now())
        ->each(fn (Campaign $c) => SendCampaignJob::dispatch($c->id));

    SocialPost::where('status', 'queued')
        ->whereNotNull('scheduled_for')
        ->where('scheduled_for', '<=', now())
        ->each(fn (SocialPost $p) => PublishSocialPostJob::dispatch($p->id));
})->everyMinute()->name('dispatch-scheduled')->withoutOverlapping();

/*
 * Orders paid but not delivered after 10 minutes mean the upstream is failing
 * quietly. The owner should hear it from the system, not from the customer.
 */
Schedule::call(function (): void {
    $stuck = Order::where('status', OrderStatus::Paid->value)
        ->where('paid_at', '<', now()->subMinutes(10))
        ->count();

    if ($stuck > 0) {
        Log::error("{$stuck} paid orders have not been delivered for over 10 minutes.");
    }
})->everyFiveMinutes()->name('stuck-order-check');

Schedule::command('auditlogs:prune')->weekly();

/* Sprint 5 safety net. Reconcile yesterday's charges against orders each morning,
   and watch the upstream float through the day so a top-up happens before, not after,
   deliveries start failing. */
Schedule::command('reconcile', ['--date' => now()->subDay()->toDateString()])
    ->dailyAt('06:00')
    ->name('daily-reconcile');

Schedule::command('provider:balance')->hourly()->name('float-check')->withoutOverlapping();
