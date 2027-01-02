<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $campaign_id
 * @property int|null $content_piece_id
 * @property int|null $banner_id
 * @property string $platform
 * @property string $status
 * @property Carbon|null $scheduled_for
 * @property Carbon|null $published_at
 * @property string|null $error
 * @property-read ContentPiece|null $contentPiece
 * @property-read Banner|null $banner
 */
class SocialPost extends Model
{
    protected $fillable = [
        'campaign_id', 'content_piece_id', 'banner_id', 'platform',
        'status', 'scheduled_for', 'published_at', 'error',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ContentPiece, $this> */
    public function contentPiece(): BelongsTo
    {
        return $this->belongsTo(ContentPiece::class);
    }

    /** @return BelongsTo<Banner, $this> */
    public function banner(): BelongsTo
    {
        return $this->belongsTo(Banner::class);
    }
}
