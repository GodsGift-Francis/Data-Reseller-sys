<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Artisan;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('initializeCatalog')
                ->label('Add missing bundles')
                ->visible(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
                ->requiresConfirmation()
                ->modalDescription('Add missing bundles from the public price list. Existing products and supplier values are preserved. New bundles require supplier mapping before checkout.')
                ->action(function (): void {
                    abort_unless(auth()->user()?->isSuperAdmin(), 403);
                    $result = Artisan::call('catalog:initialize');
                    $notice = Notification::make()->title($result === 0 ? 'Catalog initialized' : 'Catalog initialization failed');
                    if ($result === 0) {
                        $notice->success()->body(trim(Artisan::output()))->send();
                    } else {
                        $notice->danger()->body('Check the application logs for details.')->send();
                    }
                }),
            CreateAction::make(),
        ];
    }
}
