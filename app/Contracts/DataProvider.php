<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Order;

/**
 * The upstream that actually loads the bundle onto the recipient's line.
 *
 * This is an interface because the upstream WILL change: today it may be a
 * reseller API, tomorrow a direct MNO integration, and during development it is
 * a mock. Nothing outside this contract should know or care which.
 */
interface DataProvider
{
    /** @return array{success: bool, reference: ?string, message: ?string} */
    public function deliver(Order $order): array;

    public function name(): string;
}
