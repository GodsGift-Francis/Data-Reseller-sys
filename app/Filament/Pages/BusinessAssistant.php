<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\Product;
use App\Services\AiService;
use BackedEnum;
use Filament\Actions\Action;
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
class BusinessAssistant extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|\UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?string $title = 'AI Business Assistant';

    protected string $view = 'filament.pages.business-assistant';

    public ?array $data = [];

    public ?string $answer = null;

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Textarea::make('question')
                    ->label('Ask about the business')
                    ->rows(3)
                    ->required()
                    ->placeholder('Which bundle should I push this week and why?'),
            ])
            ->statePath('data');
    }

    public function ask(AiService $ai): void
    {
        $state = $this->form->getState();

        /* Margin reaches the model only for the owner. Staff get revenue figures only. */
        $includeMargin = Auth::user()?->can('viewMargin', Product::class) ?? false;

        try {
            $this->answer = $ai->businessAnswer($state['question'], $includeMargin);
        } catch (Throwable $e) {
            Notification::make()->title('Assistant unavailable')->body($e->getMessage())->danger()->send();
        }
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('ask')->label('Ask')->action('ask')];
    }
}
