<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\ContentPiece;
use App\Models\Product;
use App\Services\AiService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Throwable;

/** @property Schema $form */
class ContentStudio extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|\UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?string $title = 'AI Content Studio';

    protected string $view = 'filament.pages.content-studio';

    public ?array $data = [];

    public ?string $output = null;

    public function mount(): void
    {
        $this->form->fill(['platform' => 'whatsapp']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('product_id')
                    ->label('Bundle')
                    ->options(fn () => Product::with('network')->active()->get()
                        ->mapWithKeys(fn (Product $p) => [$p->id => $p->name.' at GHS '
                            .number_format($p->selling_price_pesewas / 100, 2)]))
                    ->searchable()
                    ->required(),

                Select::make('platform')
                    ->options([
                        'whatsapp' => 'WhatsApp broadcast',
                        'facebook' => 'Facebook',
                        'instagram' => 'Instagram',
                        'tiktok' => 'TikTok',
                        'x' => 'X',
                        'sms' => 'SMS',
                    ])
                    ->required(),

                Textarea::make('angle')
                    ->label('Angle (optional)')
                    ->rows(2)
                    ->placeholder('e.g. students going back to school, month-end top-up'),
            ])
            ->statePath('data');
    }

    public function generate(AiService $ai): void
    {
        $state = $this->form->getState();

        $product = Product::with('network')->findOrFail($state['product_id']);

        try {
            $this->output = $ai->marketingCopy($product, $state['platform'], $state['angle'] ?? '');
        } catch (Throwable $e) {
            Notification::make()->title('Generation failed')->body($e->getMessage())->danger()->send();

            return;
        }

        ContentPiece::create([
            'user_id' => Auth::id(),
            'type' => 'ad_copy',
            'platform' => $state['platform'],
            'title' => $product->name,
            'body' => $this->output,
            'meta' => ['product_id' => $product->id, 'angle' => $state['angle'] ?? null],
            'status' => 'draft',
        ]);

        Notification::make()->title('Draft saved')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate')
                ->label('Generate')
                ->icon(Heroicon::OutlinedSparkles)
                ->action('generate'),
        ];
    }
}
