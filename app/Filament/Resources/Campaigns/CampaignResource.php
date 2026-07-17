<?php

declare(strict_types=1);

namespace App\Filament\Resources\Campaigns;

use App\Filament\Resources\Campaigns\Pages\ListCampaigns;
use App\Jobs\SendCampaignJob;
use App\Models\Campaign;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CampaignResource extends Resource
{
    protected static ?string $model = Campaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|\UnitEnum|null $navigationGroup = 'Marketing';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required(),

            Select::make('channel')
                ->options(['whatsapp' => 'WhatsApp', 'social' => 'Social'])
                ->default('whatsapp')
                ->live()
                ->required(),

            Select::make('audience')
                ->options([
                    'all' => 'Everyone',
                    'opted_in' => 'WhatsApp opt-in only',
                    'lapsed' => 'Lapsed (no order in 30 days)',
                    'high_value' => 'High value (GHS 100+ lifetime)',
                ])
                ->default('opted_in')
                ->required()
                ->helperText('Resolved at send time, so the list is never stale.'),

            /* Meta will not deliver free-text marketing outside a 24-hour window. This
               field is not optional for WhatsApp, and the send job refuses without it. */
            TextInput::make('template_name')
                ->label('Approved WhatsApp template')
                ->visible(fn ($get): bool => $get('channel') === 'whatsapp')
                ->required(fn ($get): bool => $get('channel') === 'whatsapp')
                ->helperText('Must already be approved in Meta Business Manager.'),

            Textarea::make('body')->rows(4),

            Select::make('banner_id')
                ->label('Banner')
                ->relationship('banner', 'headline')
                ->searchable(),

            DateTimePicker::make('scheduled_for')
                ->label('Send at')
                ->helperText('Leave blank to send manually.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('channel')->badge(),
                TextColumn::make('audience')->badge()->color('gray'),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'sent' => 'success',
                        'sending' => 'warning',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('sent_count')
                    ->label('Sent')
                    ->state(fn (Campaign $r): string => $r->sent_count . ' / ' . $r->recipients_count),
                TextColumn::make('failed_count')->label('Failed')->color('danger'),
                TextColumn::make('scheduled_for')->dateTime('d M, H:i')->placeholder('Manual'),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([
                EditAction::make(),

                Action::make('send')
                    ->label('Send now')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->requiresConfirmation()
                    ->modalDescription(fn (Campaign $record): string => 'This will message '
                        . $record->audienceQuery()->count() . ' customers. It cannot be undone.')
                    ->visible(fn (Campaign $record): bool => in_array($record->status, ['draft', 'failed'], true))
                    ->action(function (Campaign $record): void {
                        SendCampaignJob::dispatch($record->id);

                        Notification::make()->title('Campaign queued')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCampaigns::route('/')];
    }
}
