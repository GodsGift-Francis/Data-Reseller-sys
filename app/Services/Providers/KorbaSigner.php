<?php

declare(strict_types=1);

namespace App\Services\Providers;

use InvalidArgumentException;

class KorbaSigner
{
    public function authorization(array $payload, string $clientKey, string $secretKey): string
    {
        if (trim($clientKey) === '' || trim($secretKey) === '') {
            throw new InvalidArgumentException('Korba credentials are missing.');
        }
        ksort($payload, SORT_STRING);
        $parts = [];
        foreach ($payload as $key => $value) {
            // Decimal money is formatted as a string before signing. Nested JSON,
            // floats and booleans need a separate canonicalization contract.
            if (! is_string($value) && ! is_int($value)) {
                throw new InvalidArgumentException('Korba signing supports string and integer fields only.');
            }
            $parts[] = $key.'='.$value;
        }

        return 'HMAC '.$clientKey.':'.hash_hmac('sha256', implode('&', $parts), $secretKey);
    }
}
