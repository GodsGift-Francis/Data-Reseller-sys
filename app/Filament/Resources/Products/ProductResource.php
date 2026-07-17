<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Network;
use App\Models\Product;
use App\Policies\ProductPolicy;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static string|\UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * Prices are entered in cedis because that is how Stephen thinks and how the
     * supplier quotes. They are stored in pesewas because that is the only way to
     * count money without floating point drift. The conversion happens here, at
     * the single boundary between the two.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Bundle')
                ->columns(2)
                ->schema([
                    Select::make('network_id')
                        ->label('Network')
                        ->options(fn () => Network::active()->orderBy('sort_order')->pluck('name', 'id'))
                        ->required()
                        ->native(false),

                    TextInput::make('sku')
                        ->label('SKU')
                        ->required()
                        ->unique(ignoreRecord: true)
                        ->helperText('e.g. MTN-1GB-30D'),

                    TextInput::make('name')
                        ->required()
                        ->maxLength(120)
                        ->columnSpanFull(),

                    TextInput::make('volume_mb')
                        ->label('Volume (MB)')
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->helperText('1 GB = 1000 MB'),

                    TextInput::make('validity_days')
                        ->label('Validity (days)')
                        ->numeric()
                        ->default(30)
                        ->minValue(0)
                        ->helperText('0 means non-expiry'),

                    Textarea::make('description')
                        ->rows(2)
                        ->columnSpanFull(),
                ]),

            Section::make('Pricing')
                ->columns(2)
                ->schema([
                    /* Cost. Owner only. Never rendered anywhere else in the app. */
                    TextInput::make('base_price_cedis')
                        ->label('Base price (cost)')
                        ->prefix('GHS')
                        ->numeric()
                        ->step(0.01)
                        ->required()
                        ->visible(fn (): bool => Auth::user()?->can('viewMargin', Product::class) ?? false)
                        ->dehydrated(fn (): bool => Auth::user()?->can('viewMargin', Product::class) ?? false)
                        ->afterStateHydrated(fn (TextInput $component, ?Product $record) => $component->state(
                            $record ? number_format($record->base_price_pesewas / 100, 2, '.', '') : null
                        ))
                        ->helperText('Owner only. Never shown to customers or staff.'),

                    TextInput::make('selling_price_cedis')
                        ->label('Selling price')
                        ->prefix('GHS')
                        ->numeric()
                        ->step(0.01)
                        ->required()
                        ->afterStateHydrated(fn (TextInput $component, ?Product $record) => $component->state(
                            $record ? number_format($record->selling_price_pesewas / 100, 2, '.', '') : null
                        ))
                        ->helperText('The only price any customer ever sees.'),
                ]),

            Section::make('Visibility')
                ->columns(3)
                ->schema([
                    Toggle::make('is_active')->label('Active')->default(true),
                    Toggle::make('is_featured')->label('Featured'),
                    TextInput::make('sort_order')->numeric()->default(0),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $canSeeMargin = Auth::user()?->can('viewMargin', Product::class) ?? false;

        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('network.name')
                    ->label('Network')
                    ->badge()
                    ->sortable(),

                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('volume_label')->label('Volume'),

                TextColumn::make('validity_label')->label('Validity'),

                TextColumn::make('selling_price_pesewas')
                    ->label('Selling price')
                    ->formatStateUsing(fn (int $state): string => 'GHS ' . number_format($state / 100, 2))
                    ->sortable(),

                TextColumn::make('base_price_pesewas')
                    ->label('Cost')
                    ->formatStateUsing(fn (int $state): string => 'GHS ' . number_format($state / 100, 2))
                    ->visible($canSeeMargin)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('margin_pesewas')
                    ->label('Margin')
                    ->state(fn (Product $record): string => 'GHS ' . number_format($record->margin_pesewas / 100, 2))
                    ->color(fn (Product $record): string => $record->margin_pesewas < 0 ? 'danger' : 'success')
                    ->visible($canSeeMargin)
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->filters([
                SelectFilter::make('network_id')
                    ->label('Network')
                    ->relationship('network', 'name'),
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([
                BulkActionGroup::make([DeleteBulkAction::make()]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }
}
