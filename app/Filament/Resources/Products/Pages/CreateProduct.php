<?php

declare(strict_types=1);

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use Filament\Resources\Pages\CreateRecord;

class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;

    /** The cedis-to-pesewas boundary. Nothing below this line sees a float. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['base_price_pesewas'] = (int) round(((float) ($data['base_price_cedis'] ?? 0)) * 100);
        $data['selling_price_pesewas'] = (int) round(((float) ($data['selling_price_cedis'] ?? 0)) * 100);

        unset($data['base_price_cedis'], $data['selling_price_cedis']);

        return $data;
    }
}
