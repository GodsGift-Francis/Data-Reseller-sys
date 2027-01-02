<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Defence layer three. This is the shape of a product on every public surface:
 * portal, USSD, WhatsApp. There is no base price here and there never will be.
 *
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'network' => [
                'code' => $this->network->code,
                'name' => $this->network->name,
                'brand_color' => $this->network->brand_color,
            ],
            'volume_mb' => $this->volume_mb,
            'volume_label' => $this->volume_label,
            'validity_days' => $this->validity_days,
            'validity_label' => $this->validity_label,
            'price' => [
                'pesewas' => $this->selling_price_pesewas,
                'cedis' => $this->selling_price_pesewas / 100,
                'formatted' => $this->selling_price->format(),
            ],
            'is_featured' => $this->is_featured,
        ];
    }
}
