<?php

declare(strict_types=1);

namespace App\Enums;

enum DeliveryState: string
{
    case Accepted = 'accepted';
    case Delivered = 'delivered';
    case Rejected = 'rejected';
    case Retryable = 'retryable';
    case Unknown = 'unknown';

    public static function fromResult(array $result): self
    {
        // Legacy success booleans do not establish fulfillment.
        return self::tryFrom((string) ($result['state'] ?? '')) ?? self::Unknown;
    }
}
