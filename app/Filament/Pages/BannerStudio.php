<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\Banner;
use App\Models\Product;
use App\Services\BannerService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Throwable;

/** @property Schema $form */
class BannerStudio extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|\UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?string $title = 'Banner Studio';

    protected string $view = 'filament.pages.banner-studio';

    public ?array $data = [];

    public ?Banner $banner = null;

    public function mount(): void
    {
        $this->form->fill(['preset' => 'square']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('product_id')
                    ->label('Bundle')
                    ->options(fn () => Product::active()->pluck('name', 'id'))
                    ->searchable()
                    ->required(),

                Select::make('preset')
                    ->options([
                        'square' => 'Square 1080x1080 (feed)',
                        'story' => 'Story 1080x1920 (status, TikTok)',
                        'wide' => 'Wide 1200x628 (link preview)',
                    ])
                    ->required(),

                /* Blank means "use the live price". Leave it blank and the banner can
                   never go stale against the catalogue. */
                TextInput::make('headline')->placeholder('Leave blank to use the live price'),
                TextInput::make('subline')->placeholder('Leave blank for the network and validity'),
            ])
            ->statePath('data');
    }

    public function generate(BannerService $banners): void
    {
        $state = $this->form->getState();

        try {
            $this->banner = $banners->generate(
                Product::with('network')->findOrFail($state['product_id']),
                $state['preset'],
                $state['headline'] ?: null,
                $state['subline'] ?: null,
            );

            Notification::make()->title('Banner created')->success()->send();
        } catch (Throwable $e) {
            Notification::make()->title('Banner failed')->body($e->getMessage())->danger()->send();
        }
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('generate')->label('Generate banner')->action('generate')];
    }
}
