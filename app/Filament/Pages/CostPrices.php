<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\Product;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * Every profit figure in this system is a lie until these are filled in, because a
 * cost of zero makes every bundle look like 100% margin. Editing 30 products one
 * at a time to fix that is a chore nobody does, so it gets one screen.
 *
 * Owner only. This page is the cost list.
 */
/** @property Schema $form */
class CostPrices extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|\UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?string $title = 'Cost prices';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.cost-prices';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->isSuperAdmin() ?? false;
    }

    public function mount(): void
    {
        $this->form->fill([
            'products' => Product::with('network')
                ->orderBy('network_id')
                ->orderBy('volume_mb')
                ->get()
                ->map(fn (Product $p) => [
                    'id' => $p->id,
                    'label' => $p->network->name.' '.$p->volume_label,
                    'selling' => number_format($p->selling_price_pesewas / 100, 2, '.', ''),
                    'cost' => number_format($p->base_price_pesewas / 100, 2, '.', ''),
                    'provider_code' => $p->provider_code,
                    'provider_network' => $p->provider_network,
                ])
                ->all(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Repeater::make('products')
                    ->hiddenLabel()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->columns(5)
                    ->schema([
                        TextInput::make('label')->label('Bundle')->disabled(),
                        TextInput::make('selling')->label('Selling')->prefix('GHS')->disabled(),
                        TextInput::make('cost')
                            ->label('Your cost')
                            ->prefix('GHS')
                            ->numeric()
                            ->step(0.01)
                            ->required(),
                        TextInput::make('provider_code')
                            ->label('Provider code')
                            ->helperText('The upstream bundle code. Delivery fails without it.'),
                        TextInput::make('provider_network')
                            ->label('Provider network')
                            ->helperText('The network value this provider expects, e.g. YELLO or AT_PREMIUM. Leave blank to use the network map in Settings.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $rows = $this->form->getState()['products'] ?? [];
        $warnings = [];

        foreach ($rows as $row) {
            $product = Product::find($row['id']);

            if (! $product) {
                continue;
            }

            $costPesewas = (int) round(((float) $row['cost']) * 100);

            /* A cost above the selling price is nearly always a typo, and silently
               accepting it means selling at a loss all week without noticing. */
            if ($costPesewas > $product->selling_price_pesewas) {
                $warnings[] = $row['label'];
            }

            $product->update([
                'base_price_pesewas' => $costPesewas,
                'provider_code' => $row['provider_code'] ?: null,
                'provider_network' => ($row['provider_network'] ?? null) ?: null,
            ]);
        }

        if ($warnings !== []) {
            Notification::make()
                ->title('Saved, but check these')
                ->body('Cost is above the selling price on: '.implode(', ', $warnings))
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()->title('Cost prices saved')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('save')->label('Save all')->action('save')];
    }
}
