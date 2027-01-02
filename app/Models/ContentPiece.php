<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $type
 * @property string|null $platform
 * @property string|null $title
 * @property string $body
 * @property array<string, mixed>|null $meta
 * @property string $status
 * @property-read User|null $user
 */
class ContentPiece extends Model
{
    protected $fillable = ['user_id', 'type', 'platform', 'title', 'body', 'meta', 'status'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
