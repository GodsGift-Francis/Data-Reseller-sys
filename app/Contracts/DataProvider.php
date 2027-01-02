<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\DeliveryState;
use App\Models\Order;

/**
 * The upstream that actually loads the bundle onto the recipient's line.
 *
 * This is an interface because the upstream WILL change: today it may be a
 * reseller API, tomorrow a direct MNO integration, and during development it is
 * a mock. Nothing outside this contract should know or care which.
 *
 * Result shape (deliver and checkStatus both):
 *   state       DeliveryState  delivered | processing (accepted, unconfirmed) | failed
 *   success     bool           true only when state is delivered (legacy convenience)
 *   reference   ?string        the provider's own reference for the order
 *   message     ?string        provider/error detail for logs and failure_reason
 *   provider    string         stable key of the provider that owns the order
 *                              ('delivery', 'delivery.secondary', 'mock', ...)
 *   permanent   bool           failed and retrying/failing over cannot help
 *   failoverable bool          failed here, but another provider may succeed
 *
 * A provider that accepted the order MUST return processing, never failed:
 * failed invites a retry or a failover, and either can load the bundle twice.
 */
interface DataProvider
{
    /**
     * @return array{state: DeliveryState, success: bool, reference: ?string, message: ?string, provider: string, permanent: bool, failoverable: bool}
     */
    public function deliver(Order $order): array;

    /**
     * Ask the provider what became of an accepted (processing) order.
     * Providers with no status endpoint return processing; the webhook and the
     * poll timeout are then what resolve the order.
     *
     * @return array{state: DeliveryState, success: bool, reference: ?string, message: ?string, provider: string, permanent: bool, failoverable: bool}
     */
    public function checkStatus(Order $order): array;

    /** Stable internal key, stored on the order so polling/webhooks find the owner. */
    public function key(): string;

    public function name(): string;
}
