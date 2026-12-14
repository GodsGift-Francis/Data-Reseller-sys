<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when the upstream will never succeed for this order (bad number, bundle
 * withdrawn, account suspended). A non-permanent exception is uncertain unless
 * the adapter explicitly guarantees that retrying cannot duplicate a purchase.
 */
class DeliveryException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $permanent = false,
        public readonly bool $safeToRetry = false,
    ) {
        parent::__construct($message);
    }
}
