<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\Order;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;

class RevenueChart extends ChartWidget
{
    protected ?string $heading = 'Revenue, last 30 days';

    protected static ?int $sort = 2;

    protected function getData(): array
    {
        /* One grouped query, not 30. A dashboard that fires a query per day is the
           first thing to fall over when the order table grows. */
        $rows = Order::revenueBearing()
            ->where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->selectRaw('DATE(created_at) AS d, SUM(selling_price_pesewas) AS total')
            ->groupByRaw('DATE(created_at)')
            ->pluck('total', 'd');

        $labels = [];
        $values = [];

        for ($i = 29; $i >= 0; $i--) {
            $day = Carbon::today()->subDays($i);
            $key = $day->toDateString();

            $labels[] = $day->format('d M');
            $values[] = round(((int) ($rows[$key] ?? 0)) / 100, 2);
        }

        return [
            'datasets' => [[
                'label' => 'Revenue (GHS)',
                'data' => $values,
                'borderColor' => '#059669',
                'backgroundColor' => 'rgba(5, 150, 105, 0.1)',
                'fill' => true,
                'tension' => 0.3,
            ]],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
