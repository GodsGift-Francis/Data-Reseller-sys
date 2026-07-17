<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Ordering is deliberately closed (kill switch) or the daily cap is reached. Distinct
 * from a validation error: the request was fine, we are just not taking it right now.
 * Channels catch this and show a calm "try again later", not an error.
 */
class OrdersClosedException extends RuntimeException
{
}
