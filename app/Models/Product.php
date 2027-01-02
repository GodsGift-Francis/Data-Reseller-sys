<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $network_id
 * @property string $sku
 * @property string|null $provider_code
 * @property string|null $provider_network
 * @property string $name
 * @property int $volume_mb
 * @property int $validity_days
 * @property int $base_price_pesewas
 * @property int $selling_price_pesewas
 * @property bool $is_active
 * @property bool $is_featured
 * @property int $sort_order
 * @property string|null $description
 * @property-read Money $selling_price
 * @property-read Money $base_price
 * @property-read int $margin_pesewas
 * @property-read string $volume_label
 * @property-read string $validity_label
 * @property-read Network $network
 * @property-read Collection<int, Order> $orders
 *
 * @method static Builder<Product> active()
 */
class Product extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'network_id', 'sku', 'provider_code', 'provider_network', 'name', 'volume_mb', 'validity_days',
        'base_price_pesewas', 'selling_price_pesewas',
        'is_active', 'is_featured', 'sort_order', 'description',
    ];

    /**
     * Defence layer one. If a product is ever serialised to JSON by accident,
     * from a controller, a Livewire payload, or an event, the cost does not go
     * with it. The other two layers are the Filament resource and the API resource.
     */
    protected $hidden = ['base_price_pesewas'];

    /**
     * These mirror the database defaults so a freshly built model has them before
     * it is saved, not only after it is reloaded. Without this, code that reasons
     * about a just-created product, and any test that omits is_active, sees null
     * where the database would later put true, and treats a live bundle as inactive.
     */
    protected $attributes = [
        'is_active' => true,
        'is_featured' => false,
        'validity_days' => 0,
        'sort_order' => 0,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
        ];
    }

    /** @return BelongsTo<Network, $this> */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** The only price any customer surface may render. */
    protected function sellingPrice(): Attribute
    {
        return Attribute::get(fn (): Money => Money::fromPesewas($this->selling_price_pesewas));
    }

    /** Admin only. Guarded by ProductPolicy::viewMargin(). */
    protected function basePrice(): Attribute
    {
        return Attribute::get(fn (): Money => Money::fromPesewas($this->base_price_pesewas));
    }

    protected function marginPesewas(): Attribute
    {
        return Attribute::get(fn (): int => $this->selling_price_pesewas - $this->base_price_pesewas);
    }

    /** "1 GB", "500 MB", "5.5 GB". Customers think in GB, the DB thinks in MB. */
    protected function volumeLabel(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->volume_mb < 1000) {
                return $this->volume_mb.' MB';
            }
            $gb = $this->volume_mb / 1000;

            return rtrim(rtrim(number_format($gb, 1), '0'), '.').' GB';
        });
    }

    protected function validityLabel(): Attribute
    {
        return Attribute::get(fn (): string => $this->validity_days === 0
            ? 'Non-expiry'
            : $this->validity_days.' day'.($this->validity_days === 1 ? '' : 's'));
    }
}
