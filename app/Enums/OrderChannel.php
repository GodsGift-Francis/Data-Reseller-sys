<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderChannel: string
{
    case Ussd = 'ussd';
    case Whatsapp = 'whatsapp';
    case Portal = 'portal';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Ussd => 'USSD',
            self::Whatsapp => 'WhatsApp',
            self::Portal => 'Customer Portal',
            self::Admin => 'Admin',
        };
    }
}
