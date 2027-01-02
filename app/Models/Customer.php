<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $msisdn
 * @property string|null $name
 * @property string|null $email
 * @property bool $whatsapp_opt_in
 * @property int $orders_count
 * @property int $lifetime_value_pesewas
 * @property Carbon|null $last_ordered_at
 * @property-read Money $lifetime_value
 * @property-read User|null $user
 * @property-read Collection<int, Order> $orders
 */
class Customer extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'msisdn', 'name', 'email',
        'whatsapp_opt_in', 'orders_count', 'lifetime_value_pesewas', 'last_ordered_at',
    ];

    protected function casts(): array
    {
        return [
            'whatsapp_opt_in' => 'boolean',
            'last_ordered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function network(): ?Network
    {
        return Network::forMsisdn($this->msisdn);
    }

    protected function lifetimeValue(): Attribute
    {
        return Attribute::get(fn (): Money => Money::fromPesewas($this->lifetime_value_pesewas));
    }
}
