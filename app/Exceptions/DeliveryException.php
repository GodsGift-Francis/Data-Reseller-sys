<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a delivery attempt fails before the provider accepts the order.
 *
 * permanent: the upstream will never succeed for this order (bad number, bundle
 * withdrawn, no provider code). Retrying and failing over are both wrong; refund.
 *
 * failoverable: this provider cannot deliver right now but another might (outage,
 * empty float, bad credentials on this account). Defaults to "not permanent",
 * because a transient failure is exactly what a second upstream is for. A
 * permanent failure is never failoverable, whatever the caller passes: shopping
 * a genuinely bad order around risks a double load at a weak duplicate guard.
 */
class DeliveryException extends RuntimeException
{
    public readonly bool $failoverable;

    public function __construct(
        string $message,
        public readonly bool $permanent = false,
        ?bool $failoverable = null,
    ) {
        parent::__construct($message);

        $this->failoverable = ! $permanent && ($failoverable ?? true);
    }
}
