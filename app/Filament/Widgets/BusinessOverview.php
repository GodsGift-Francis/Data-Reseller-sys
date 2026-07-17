<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

/**
 * Revenue counts only orders that were actually paid. Pending orders are intent,
 * not money, and a dashboard that inflates them teaches the owner to distrust it.
 * Profit is rendered only for the owner.
 */
class BusinessOverview extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $revenue = (int) Order::revenueBearing()->sum('selling_price_pesewas');
        $today = (int) Order::revenueBearing()->whereDate('created_at', today())->sum('selling_price_pesewas');

        $stats = [
            Stat::make('Revenue today', 'GHS ' . number_format($today / 100, 2))
                ->description(Order::whereDate('created_at', today())->count() . ' orders today')
                ->color('success'),

            Stat::make('Revenue all time', 'GHS ' . number_format($revenue / 100, 2)),

            Stat::make('Customers', Customer::count()),

            Stat::make('Active bundles', Product::active()->count()),
        ];

        if (Auth::user()?->can('viewMargin', Product::class)) {
            $profit = (int) Order::revenueBearing()
                ->selectRaw('COALESCE(SUM(selling_price_pesewas - base_price_pesewas), 0) AS p')
                ->value('p');

            $stats[] = Stat::make('Profit all time', 'GHS ' . number_format($profit / 100, 2))
                ->description('Owner only')
                ->color('warning');
        }

        return $stats;
    }
}
