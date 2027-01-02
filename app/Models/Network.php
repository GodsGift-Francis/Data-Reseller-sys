<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $brand_color
 * @property string|null $logo_path
 * @property array<int, string>|null $msisdn_prefixes
 * @property bool $is_active
 * @property int $sort_order
 * @property-read int|null $min_selling_price_pesewas
 * @property-read Collection<int, Product> $products
 *
 * @method static Builder<Network> active()
 */
class Network extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'name', 'brand_color', 'logo_path',
        'msisdn_prefixes', 'is_active', 'sort_order',
    ];

    /* Mirror the DB defaults so a new instance is active before it is saved. */
    protected $attributes = [
        'is_active' => true,
        'sort_order' => 0,
    ];

    protected function casts(): array
    {
        return [
            'msisdn_prefixes' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Resolve a network from an E.164 Ghanaian number by its 2-digit NDC.
     * Ghana's plan is closed and fixed length, so this is a lookup, not a guess.
     */
    public static function forMsisdn(string $msisdn): ?self
    {
        $digits = preg_replace('/\D+/', '', $msisdn);
        if (! str_starts_with((string) $digits, '233') || strlen((string) $digits) !== 12) {
            return null;
        }
        $ndc = substr((string) $digits, 3, 2);

        /* Called once per WhatsApp message and once per keystroke in the portal.
           The routing table changes about once a decade. Cache it. */
        $networks = Cache::remember(
            'networks:active',
            now()->addDay(),
            fn () => static::active()->get(),
        );

        return $networks->first(
            fn (self $n) => in_array($ndc, $n->msisdn_prefixes ?? [], true)
        );
    }
}
