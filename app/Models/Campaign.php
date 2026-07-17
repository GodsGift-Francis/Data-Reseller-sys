<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Campaign extends Model
{
    protected $fillable = [
        'name', 'channel', 'status', 'audience', 'template_name', 'body', 'banner_id',
        'scheduled_for', 'sent_at', 'recipients_count', 'sent_count', 'failed_count',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function banner(): BelongsTo
    {
        return $this->belongsTo(Banner::class);
    }

    /**
     * The audience is resolved at send time, not at draft time. A "lapsed" list
     * built on Monday and sent on Friday would message people who bought on Tuesday.
     */
    public function audienceQuery(): Builder
    {
        $query = Customer::query()->whereNotNull('msisdn');

        return match ($this->audience) {
            'lapsed' => $query->where('orders_count', '>', 0)
                ->where('last_ordered_at', '<', now()->subDays(30)),
            'opted_in' => $query->where('whatsapp_opt_in', true),
            'high_value' => $query->where('lifetime_value_pesewas', '>=', 10000),   // GHS 100+
            default => $query,
        };
    }
}
