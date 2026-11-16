<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\DataSiteBuilderReconciliationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileDataSiteBuilderOrderJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public int $uniqueFor = 90;

    public function __construct(public readonly int $orderId)
    {
        $this->onQueue('delivery');
    }

    public function uniqueId(): string
    {
        return 'datasitebuilder-order-'.$this->orderId;
    }

    public function handle(DataSiteBuilderReconciliationService $reconciliation): void
    {
        $reconciliation->reconcile($this->orderId);
    }
}
