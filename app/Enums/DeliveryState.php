<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an upstream says about one delivery attempt.
 *
 * Processing is the state Sprint 1 exists for: credible Ghana reseller APIs
 * accept an order first and only confirm the bundle later, by webhook or by
 * polling a status endpoint. Treating "accepted" as "delivered" would tell the
 * customer a bundle landed when it may still fail, and treating it as "failed"
 * would fail over and buy the same bundle twice.
 */
enum DeliveryState: string
{
    case Delivered = 'delivered';
    case Processing = 'processing';
    case Failed = 'failed';
}
