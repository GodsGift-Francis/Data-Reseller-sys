<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Only SuperAdmin may ever see a base price or a margin. Everything downstream
 * (Filament columns, policies, API resources) reads this enum, so widening or
 * narrowing access is a one-line change here rather than a hunt through blades.
 */
enum Role: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case Support = 'support';
    case Customer = 'customer';

    public function label(): string
    {
        return str($this->value)->headline()->toString();
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
