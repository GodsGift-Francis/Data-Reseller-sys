<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Ghana's numbering plan is closed and fixed length: every national significant
 * number is exactly 9 digits, a 2-digit National Destination Code plus a 7-digit
 * subscriber number.
 *
 *   Mobile NDC   20-29 and 50-59
 *   Fixed NDC    30-39
 *
 * Anything else is not a Ghana number, so a single rule rejects the typos,
 * prices and years that would otherwise be accepted as recipients and burn a
 * real bundle on a wrong number.
 */
class MsisdnService
{
    /** @return string E.164 (+233XXXXXXXXX), or '' if not a valid Ghana number. */
    public function normalise(string $raw): string
    {
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        if ($d === '') {
            return '';
        }

        if (str_starts_with($d, '00233')) {
            $d = substr($d, 5);
        } elseif (str_starts_with($d, '233')) {
            $d = substr($d, 3);
        }

        /* Scraped and typed data is full of +233 with the trunk 0 left in. */
        while (strlen($d) > 9 && $d[0] === '0') {
            $d = substr($d, 1);
        }

        if (strlen($d) !== 9) {
            return '';
        }

        $ndc = (int) substr($d, 0, 2);
        $valid = ($ndc >= 20 && $ndc <= 29) || ($ndc >= 30 && $ndc <= 39) || ($ndc >= 50 && $ndc <= 59);
        if (! $valid) {
            return '';
        }

        if (preg_match('/^(\d)\1{8}$/', $d) || $d === '123456789') {
            return '';
        }

        return '+233' . $d;
    }

    public function isValid(string $raw): bool
    {
        return $this->normalise($raw) !== '';
    }

    /** 0244123456, the form Ghanaians actually read and dial. */
    public function toLocal(string $e164): string
    {
        $d = preg_replace('/\D+/', '', $e164) ?? '';

        return str_starts_with($d, '233') ? '0' . substr($d, 3) : $d;
    }
}
