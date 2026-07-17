<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers;

use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Customer;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'msisdn';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('msisdn')->label('Number')->required()->unique(ignoreRecord: true),
            TextInput::make('name'),
            TextInput::make('email')->email(),
            Toggle::make('whatsapp_opt_in')->label('WhatsApp marketing opt-in'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('lifetime_value_pesewas', 'desc')
            ->columns([
                TextColumn::make('msisdn')->label('Number')->searchable()->copyable(),
                TextColumn::make('name')->searchable()->placeholder('Unknown'),

                TextColumn::make('orders_count')->label('Orders')->sortable(),

                TextColumn::make('lifetime_value_pesewas')
                    ->label('Lifetime value')
                    ->formatStateUsing(fn (int $state): string => 'GHS ' . number_format($state / 100, 2))
                    ->sortable(),

                TextColumn::make('last_ordered_at')
                    ->label('Last order')
                    ->since()
                    ->sortable()
                    ->placeholder('Never'),

                IconColumn::make('whatsapp_opt_in')->label('WhatsApp')->boolean(),
            ])
            ->filters([
                /* The list worth marketing to: they bought once and went quiet. */
                Filter::make('lapsed')
                    ->label('Lapsed (30+ days)')
                    ->query(fn ($q) => $q->where('orders_count', '>', 0)
                        ->where('last_ordered_at', '<', now()->subDays(30))),

                Filter::make('opted_in')
                    ->label('WhatsApp opt-in')
                    ->query(fn ($q) => $q->where('whatsapp_opt_in', true)),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCustomers::route('/')];
    }
}
