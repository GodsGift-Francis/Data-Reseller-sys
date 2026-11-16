<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\DeliveryState;
use App\Enums\OrderStatus;
use App\Jobs\ReconcileKorbaOrderJob;
use App\Models\Order;
use App\Services\KorbaReconciliationService;
use Illuminate\Console\Command;

class ReconcileKorbaOrders extends Command
{
    protected $signature = 'korba:reconcile {reference?} {--limit=25} {--dispatch : Queue checks instead of waiting for each provider response}';

    protected $description = 'Reconcile accepted or uncertain Korba orders by their stable transaction reference.';

    public function handle(KorbaReconciliationService $reconciliation): int
    {
        $query = Order::query()
            ->where('status', OrderStatus::Processing->value)
            ->where('delivery_provider', 'korba')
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
                ReconcileKorbaOrderJob::dispatch($order->id);
                continue;
            }

            $state = $reconciliation->reconcile($order->id);
            $this->line($order->reference.': '.($state?->value ?? 'still pending or needs review'));
        }

        $this->info($this->option('dispatch')
            ? 'Queued '.$orders->count().' Korba status checks.'
            : 'Checked '.$orders->count().' Korba orders.');

        return self::SUCCESS;
    }
}
