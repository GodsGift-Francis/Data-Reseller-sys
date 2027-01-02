<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders\Pages;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\OrderResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    /** The tabs are the working day: what needs chasing, what is done. */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All'),

            'needs_attention' => Tab::make('Needs attention')
                ->modifyQueryUsing(fn ($q) => $q->whereIn('status', [
                    OrderStatus::Failed->value,
                    OrderStatus::Paid->value,
                    OrderStatus::Processing->value,
                    OrderStatus::RefundPending->value,
                ]))
                ->badge(fn () => OrderResource::getModel()::whereIn('status', [
                    OrderStatus::Failed->value,
                    OrderStatus::Paid->value,
                    OrderStatus::Processing->value,
                    OrderStatus::RefundPending->value,
                ])->count())
                ->badgeColor('warning'),

            'delivered' => Tab::make('Delivered')
                ->modifyQueryUsing(fn ($q) => $q->where('status', OrderStatus::Delivered->value)),

            'pending' => Tab::make('Unpaid')
                ->modifyQueryUsing(fn ($q) => $q->where('status', OrderStatus::Pending->value)),
        ];
    }
}
