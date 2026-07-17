<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class Setting extends Model
{
    protected $fillable = ['group', 'key', 'value', 'is_encrypted'];

    protected function casts(): array
    {
        return [
            'value' => 'array',
            'is_encrypted' => 'boolean',
        ];
    }

    /** API keys and tokens never sit in plaintext in the database. */
    public function decoded(): mixed
    {
        $raw = $this->value;
        if ($this->is_encrypted && is_string($raw)) {
            return Crypt::decryptString($raw);
        }

        return $raw;
    }
}
