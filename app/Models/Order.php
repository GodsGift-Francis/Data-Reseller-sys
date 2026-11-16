<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DeliveryState;
use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'reference', 'customer_id', 'product_id', 'recipient_msisdn',
        'status', 'channel', 'base_price_pesewas', 'selling_price_pesewas',
        'payment_reference', 'paid_at', 'delivered_at', 'failure_reason',
        'refunded_at', 'refund_reference', 'refund_reason',
        'delivery_attempts', 'provider_reference',
        'delivery_state', 'delivery_provider', 'delivery_submitted_at', 'delivery_message',
    ];

    protected $hidden = ['base_price_pesewas', 'delivery_message'];

    /* Mirror the DB default so counting attempts works before the first save. */
    protected $attributes = [
        'delivery_attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'channel' => OrderChannel::class,
            'paid_at' => 'datetime',
            'delivered_at' => 'datetime',
            'refunded_at' => 'datetime',
            'delivery_state' => DeliveryState::class,
            'delivery_submitted_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function canRetryDelivery(): bool
    {
        return $this->paid_at !== null && $this->refunded_at === null
            && in_array($this->status, [OrderStatus::Paid, OrderStatus::Failed], true)
            && $this->hasNoUnresolvedDelivery();
    }

    public function canRefund(): bool
    {
        return $this->paid_at !== null && $this->refunded_at === null
            && in_array($this->status, [OrderStatus::Paid, OrderStatus::Failed], true)
            && $this->hasNoUnresolvedDelivery();
    }

    private function hasNoUnresolvedDelivery(): bool
    {
        return in_array($this->delivery_state, [DeliveryState::Rejected, DeliveryState::Retryable], true)
            || ($this->delivery_state === null && (int) $this->delivery_attempts === 0);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Money we actually kept. A refunded order is not revenue, and counting it
     * would make every report and every profit figure a lie.
     */
    public function scopeRevenueBearing(Builder $query): Builder
    {
        return $query->whereIn('status', [
            OrderStatus::Paid->value,
            OrderStatus::Processing->value,
            OrderStatus::Delivered->value,
        ])->whereNull('refunded_at');
    }

    protected function sellingPrice(): Attribute
    {
        return Attribute::get(fn (): Money => Money::fromPesewas($this->selling_price_pesewas));
    }

    protected function marginPesewas(): Attribute
    {
        return Attribute::get(fn (): int => $this->selling_price_pesewas - $this->base_price_pesewas);
    }
}
