<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\Product;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class TopBundles extends TableWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Best sellers, last 30 days';

    public function table(Table $table): Table
    {
        return $table
            ->query(
                Product::query()
                    ->with('network')
                    ->withCount(['orders' => fn (Builder $q) => $q
                        ->revenueBearing()
                        ->where('orders.created_at', '>=', now()->subDays(30))])
                    ->withSum(['orders as revenue' => fn (Builder $q) => $q
                        ->revenueBearing()
                        ->where('orders.created_at', '>=', now()->subDays(30))], 'selling_price_pesewas')
                    ->orderByDesc('orders_count')
                    ->limit(10)
            )
            ->paginated(false)
            ->columns([
                TextColumn::make('network.name')->badge()->label('Network'),
                TextColumn::make('name')->label('Bundle'),
                TextColumn::make('orders_count')->label('Sold'),
                TextColumn::make('revenue')
                    ->label('Revenue')
                    ->formatStateUsing(fn ($state): string => 'GHS ' . number_format(((int) $state) / 100, 2)),
            ]);
    }
}
