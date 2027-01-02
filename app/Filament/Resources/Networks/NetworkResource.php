<?php

declare(strict_types=1);

namespace App\Filament\Resources\Networks;

use App\Filament\Resources\Networks\Pages\ListNetworks;
use App\Models\Network;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class NetworkResource extends Resource
{
    protected static ?string $model = Network::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|\UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->required()->unique(ignoreRecord: true)->helperText('mtn, telecel, airteltigo'),
            TextInput::make('name')->required(),
            ColorPicker::make('brand_color')->label('Brand accent color'),
            FileUpload::make('logo_path')
                ->label('Carrier logo (optional)')
                ->image()
                ->directory('networks')
                ->maxSize(1024)
                ->helperText('Optional square logo shown in admin. Customer portal uses high-contrast carrier badges.'),
            TagsInput::make('msisdn_prefixes')
                ->label('MSISDN prefixes')
                ->helperText('2-digit NDCs, e.g. 24, 54, 55, 59. Used to route a number to its network.')
                ->required(),
            Toggle::make('is_active')->default(true),
            TextInput::make('sort_order')->numeric()->default(0),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('code')->badge(),
                ColorColumn::make('brand_color')->label('Color'),
                TextColumn::make('msisdn_prefixes')->badge()->label('Prefixes'),
                TextColumn::make('products_count')->counts('products')->label('Bundles'),
                IconColumn::make('is_active')->boolean(),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListNetworks::route('/')];
    }
}
