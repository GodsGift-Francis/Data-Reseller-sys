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
    /**
     * Retryable means the supplier definitively did NOT accept a purchase.
     * Unknown/accepted must be reconciled with the same supplier, never resubmitted.
     * Legacy success is informational only; consumers require an explicit state.
     *
     * @return array{state?: string, success: bool, reference: ?string, message: ?string, provider?: string}
     */
    public function deliver(Order $order): array;

    public function name(): string;
}
