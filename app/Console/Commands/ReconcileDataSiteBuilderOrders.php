<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Jobs\ReconcileDataSiteBuilderOrderJob;
use App\Models\Order;
use App\Services\DataSiteBuilderReconciliationService;
use Illuminate\Console\Command;

class ReconcileDataSiteBuilderOrders extends Command
{
    protected $signature = 'datasitebuilder:reconcile {reference?} {--limit=25} {--dispatch : Queue checks instead of waiting for each provider response}';

    protected $description = 'Reconcile accepted or uncertain Data Site Builder orders without submitting another purchase.';

    public function handle(DataSiteBuilderReconciliationService $reconciliation): int
    {
        $query = Order::query()
            ->where('status', OrderStatus::Processing->value)
            ->where('delivery_provider', 'datasitebuilder')
            ->whereIn('delivery_state', [DeliveryState::Accepted->value, DeliveryState::Unknown->value])
            ->where('delivery_submitted_at', '<=', now()->subSeconds(20))
            ->orderBy('delivery_submitted_at');

        if ($reference = $this->argument('reference')) {
            $query->where('reference', $reference);
        }

        $limit = max(1, min(100, (int) $this->option('limit')));
        $orders = $query->limit($limit)->get(['id', 'reference']);

        foreach ($orders as $order) {
            if ($this->option('dispatch')) {
                ReconcileDataSiteBuilderOrderJob::dispatch($order->id);
                continue;
            }

            $state = $reconciliation->reconcile($order->id);
            $this->line($order->reference.': '.($state?->value ?? 'still pending or needs review'));
        }

        $this->info($this->option('dispatch')
            ? 'Queued '.$orders->count().' Data Site Builder status checks.'
            : 'Checked '.$orders->count().' Data Site Builder orders.');

        return self::SUCCESS;
    }
}
