<?php

declare(strict_types=1);

namespace App\Filament\Resources\Orders;

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Jobs\DeliverBundleJob;
use App\Models\Order;
use App\Models\Product;
use App\Services\OrderService;
use App\Services\RefundService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static string|\UnitEnum|null $navigationGroup = 'Sales';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'reference';

    /** Orders are a record of what happened. They are read, never hand-edited. */
    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        $canSeeMargin = Auth::user()?->can('viewMargin', Product::class) ?? false;

        return $schema->components([
            Section::make('Order')->columns(3)->schema([
                TextEntry::make('reference')->copyable(),
                TextEntry::make('status')->badge(),
                TextEntry::make('channel')->badge(),
                TextEntry::make('product.name')->label('Bundle'),
                TextEntry::make('recipient_msisdn')->label('Recipient'),
                TextEntry::make('created_at')->dateTime('d M Y, H:i'),
                TextEntry::make('delivery_state')->badge()->placeholder('Not submitted'),
                TextEntry::make('delivery_provider')->placeholder('None'),
                TextEntry::make('provider_reference')->placeholder('Not received'),
                TextEntry::make('delivery_submitted_at')->dateTime()->placeholder('Not submitted'),
                TextEntry::make('delivery_message')->label('Delivery note')->columnSpanFull(),
            ]),

            Section::make('Customer')->columns(3)->schema([
                TextEntry::make('customer.msisdn')->label('Buyer'),
                TextEntry::make('customer.name')->label('Name')->placeholder('Not given'),
                TextEntry::make('customer.orders_count')->label('Total orders'),
            ]),

            Section::make('Money')->columns(3)->schema([
                TextEntry::make('selling_price_pesewas')
                    ->label('Charged')
                    ->formatStateUsing(fn (int $state): string => 'GHS '.number_format($state / 100, 2)),

                TextEntry::make('base_price_pesewas')
                    ->label('Cost')
                    ->formatStateUsing(fn (int $state): string => 'GHS '.number_format($state / 100, 2))
                    ->visible($canSeeMargin),

                TextEntry::make('margin_pesewas')
                    ->label('Profit')
                    ->state(fn (Order $record): string => 'GHS '.number_format($record->margin_pesewas / 100, 2))
                    ->visible($canSeeMargin),

                TextEntry::make('payment_reference')->placeholder('None'),
                TextEntry::make('paid_at')->dateTime()->placeholder('Unpaid'),
                TextEntry::make('delivered_at')->dateTime()->placeholder('Not delivered'),
            ]),

            Section::make('Failure')
                ->visible(fn (Order $record): bool => $record->status === OrderStatus::Failed)
                ->schema([TextEntry::make('failure_reason')->columnSpanFull()]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $canSeeMargin = Auth::user()?->can('viewMargin', Product::class) ?? false;

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reference')->searchable()->copyable()->fontFamily('mono'),
                TextColumn::make('customer.msisdn')->label('Buyer')->searchable(),
                TextColumn::make('recipient_msisdn')->label('Recipient')->searchable()->toggleable(),
                TextColumn::make('product.name')->label('Bundle')->searchable(),

                TextColumn::make('selling_price_pesewas')
                    ->label('Charged')
                    ->formatStateUsing(fn (int $state): string => 'GHS '.number_format($state / 100, 2))
                    ->sortable()
                    ->summarize(
                        Sum::make()
                            ->label('Revenue')
                            ->formatStateUsing(fn ($state): string => 'GHS '.number_format(((int) $state) / 100, 2))
                    ),

                TextColumn::make('margin_pesewas')
                    ->label('Profit')
                    ->state(fn (Order $record): string => 'GHS '.number_format($record->margin_pesewas / 100, 2))
                    ->visible($canSeeMargin)
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (OrderStatus $state): string => $state->color())
                    ->sortable(),

                TextColumn::make('channel')->badge()->toggleable(),

                TextColumn::make('created_at')->dateTime('d M, H:i')->sortable()->label('Placed'),
            ])
            ->filters([
                SelectFilter::make('status')->options(
                    collect(OrderStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all()
                ),
                SelectFilter::make('channel')->options(
                    collect(OrderChannel::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all()
                ),
                Filter::make('today')->query(fn ($q) => $q->whereDate('created_at', today())),
            ])
            ->recordActions([
                ViewAction::make(),

                /* Delivery can fail upstream while the money is safely taken. Retrying
                   must be one click, not a database edit at 11pm. */
                Action::make('retryDelivery')
                    ->label('Retry delivery')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->requiresConfirmation()
                    ->visible(fn (Order $record): bool => $record->canRetryDelivery())
                    ->action(function (Order $record, OrderService $orders): void {
                        abort_unless($record->fresh()->canRetryDelivery(), 409, 'Delivery must be reconciled first.');
                        /* The job only acts on a Paid order, so put it back there first. */
                        $changed = Order::whereKey($record->id)
                            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Failed->value])
                            ->whereNotNull('paid_at')->whereNull('refunded_at')
                            ->where(fn ($query) => $query
                                ->whereIn('delivery_state', ['retryable', 'rejected'])
                                ->orWhere(fn ($query) => $query->whereNull('delivery_state')->where('delivery_attempts', 0)))
                            ->update([
                                'status' => OrderStatus::Paid,
                                'failure_reason' => null,
                            ]);
                        abort_unless($changed, 409, 'Delivery state changed; refresh the order.');

                        DeliverBundleJob::dispatch($record->id);

                        Notification::make()
                            ->title('Delivery queued for '.$record->reference)
                            ->success()
                            ->send();
                    }),

                /* The failure path that keeps a customer. Money back, on the record,
                   with a reason, and an SMS they did not have to ask for. */
                Action::make('refund')
                    ->label('Refund')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(fn (Order $record): string => 'This returns GHS '
                        .number_format($record->selling_price_pesewas / 100, 2)
                        .' to '.$record->customer->msisdn.' and cannot be undone.')
                    ->schema([
                        Textarea::make('reason')
                            ->required()
                            ->rows(2)
                            ->helperText('Recorded on the order and sent to the customer.'),
                    ])
                    ->visible(fn (Order $record): bool => $record->canRefund())
                    ->action(function (Order $record, array $data, RefundService $refunds): void {
                        try {
                            $refunds->refund($record, $data['reason']);

                            Notification::make()->title('Refunded '.$record->reference)->success()->send();
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('Refund failed')
                                ->body($e->getMessage())
                                ->danger()
                                ->persistent()
                                ->send();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }
}
