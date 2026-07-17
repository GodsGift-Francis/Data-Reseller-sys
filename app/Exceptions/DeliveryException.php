<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when the upstream will never succeed for this order (bad number, bundle
 * withdrawn, account suspended). Distinct from a transient failure, which should
 * be retried. The job retries transients and refunds permanents.
 */
class DeliveryException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $permanent = false)
    {
        parent::__construct($message);
    }
}
