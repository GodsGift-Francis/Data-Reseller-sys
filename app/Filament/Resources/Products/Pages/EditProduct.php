<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('base_price_cedis', $data)) {
            $data['base_price_pesewas'] = (int) round(((float) $data['base_price_cedis']) * 100);
        }
        if (array_key_exists('selling_price_cedis', $data)) {
            $data['selling_price_pesewas'] = (int) round(((float) $data['selling_price_cedis']) * 100);
        }

        unset($data['base_price_cedis'], $data['selling_price_cedis']);

        return $data;
    }
}
