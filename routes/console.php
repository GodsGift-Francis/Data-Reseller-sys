<?php

declare(strict_types=1);

use App\Jobs\PublishSocialPostJob;
use App\Jobs\SendCampaignJob;
use App\Models\Campaign;
use App\Models\SocialPost;
use App\Models\Order;
use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Jobs\ReconcileKorbaOrderJob;
use App\Jobs\ReconcileDataSiteBuilderOrderJob;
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
    $stuck = App\Models\Order::where('status', App\Enums\OrderStatus::Paid->value)
        ->where('paid_at', '<', now()->subMinutes(10))
        ->count();

    if ($stuck > 0) {
        Illuminate\Support\Facades\Log::error("{$stuck} paid orders have not been delivered for over 10 minutes.");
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

/* Korba submissions are asynchronous. Reconcile by our transaction_id; never resubmit here. */
Schedule::call(function (): void {
    Order::query()
        ->where('status', OrderStatus::Processing->value)
        ->where('delivery_provider', 'korba')
        ->whereIn('delivery_state', [DeliveryState::Accepted->value, DeliveryState::Unknown->value])
        ->where('delivery_submitted_at', '<=', now()->subSeconds(20))
        ->orderBy('delivery_submitted_at')
        ->limit(25)
        ->pluck('id')
        ->each(fn (int $id) => ReconcileKorbaOrderJob::dispatch($id));
})->everyMinute()->name('korba-order-reconciliation')->withoutOverlapping();

/* Data Site Builder submissions use order-status polling; unknown submissions are never sent twice. */
Schedule::call(function (): void {
    Order::query()
        ->where('status', OrderStatus::Processing->value)
        ->where('delivery_provider', 'datasitebuilder')
        ->whereIn('delivery_state', [DeliveryState::Accepted->value, DeliveryState::Unknown->value])
        ->where('delivery_submitted_at', '<=', now()->subSeconds(20))
        ->orderBy('delivery_submitted_at')
        ->limit(25)
        ->pluck('id')
        ->each(fn (int $id) => ReconcileDataSiteBuilderOrderJob::dispatch($id));
})->everyMinute()->name('datasitebuilder-order-reconciliation')->withoutOverlapping();
