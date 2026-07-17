<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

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
