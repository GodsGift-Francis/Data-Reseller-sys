<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderChannel;
use App\Enums\OrderStatus;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $reference
 * @property int $customer_id
 * @property int $product_id
 * @property string $recipient_msisdn
 * @property OrderStatus $status
 * @property OrderChannel $channel
 * @property int $base_price_pesewas
 * @property int $selling_price_pesewas
 * @property string|null $payment_reference
 * @property Carbon|null $paid_at
 * @property Carbon|null $delivered_at
 * @property string|null $failure_reason
 * @property Carbon|null $refunded_at
 * @property string|null $refund_reference
 * @property string|null $refund_reason
 * @property int $refund_attempts
 * @property Carbon|null $refund_last_attempt_at
 * @property Carbon|null $refund_alerted_at
 * @property Carbon|null $refund_delay_notified_at
 * @property string|null $refund_provider_id
 * @property string|null $refund_provider_reference
 * @property string|null $refund_status
 * @property Carbon|null $refund_requested_at
 * @property Carbon|null $refund_checked_at
 * @property string|null $refund_failure_reason
 * @property int $delivery_attempts
 * @property string|null $provider_reference
 * @property string|null $delivery_provider
 * @property Carbon|null $delivery_accepted_at
 * @property Carbon|null $delivery_checked_at
 * @property int $delivery_poll_attempts
 * @property-read Money $selling_price
 * @property-read int $margin_pesewas
 * @property-read Customer $customer
 * @property-read Product $product
 *
 * @method static Builder<Order> revenueBearing()
 */
class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'reference', 'customer_id', 'product_id', 'recipient_msisdn',
        'status', 'channel', 'base_price_pesewas', 'selling_price_pesewas',
        'payment_reference', 'paid_at', 'delivered_at', 'failure_reason',
        'refunded_at', 'refund_reference', 'refund_reason', 'refund_attempts',
        'refund_last_attempt_at', 'refund_alerted_at', 'refund_delay_notified_at',
        'refund_provider_id', 'refund_provider_reference', 'refund_status',
        'refund_requested_at', 'refund_checked_at', 'refund_failure_reason',
        'delivery_attempts', 'provider_reference', 'delivery_provider',
        'delivery_accepted_at', 'delivery_checked_at', 'delivery_poll_attempts',
    ];

    protected $hidden = ['base_price_pesewas'];

    /* Mirror the DB default so counting attempts works before the first save. */
    protected $attributes = [
        'delivery_attempts' => 0,
        'delivery_poll_attempts' => 0,
        'refund_attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'channel' => OrderChannel::class,
            'paid_at' => 'datetime',
            'delivered_at' => 'datetime',
            'refunded_at' => 'datetime',
            'delivery_accepted_at' => 'datetime',
            'delivery_checked_at' => 'datetime',
            'refund_last_attempt_at' => 'datetime',
            'refund_alerted_at' => 'datetime',
            'refund_delay_notified_at' => 'datetime',
            'refund_requested_at' => 'datetime',
            'refund_checked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Product, $this> */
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
