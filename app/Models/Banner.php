<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property int|null $user_id
 * @property int|null $product_id
 * @property string $preset
 * @property string|null $headline
 * @property string|null $subline
 * @property string $path
 * @property array<string, mixed>|null $meta
 * @property-read Product|null $product
 */
class Banner extends Model
{
    protected $fillable = ['user_id', 'product_id', 'preset', 'headline', 'subline', 'path', 'meta'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function url(): string
    {
        return str_starts_with($this->path, 'http')
            ? $this->path
            : Storage::url($this->path);
    }
}
