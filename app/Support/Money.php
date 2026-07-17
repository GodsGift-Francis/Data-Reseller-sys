<?php

declare(strict_types=1);

namespace App\Support;

use Stringable;

/**
 * A value object over an integer number of pesewas.
 *
 * Every price in Datari is an integer. Floats are banned: 0.1 + 0.2 is not
 * 0.3 in binary floating point, and a reseller that quietly loses a pesewa per
 * transaction loses money and trust. Formatting happens here and only here, so
 * "GHS 5.50" looks identical in Filament, on WhatsApp, and on an invoice.
 */
final readonly class Money implements Stringable
{
    public function __construct(public int $pesewas)
    {
    }

    public static function fromCedis(float|int|string $cedis): self
    {
        return new self((int) round(((float) $cedis) * 100));
    }

    public static function fromPesewas(int $pesewas): self
    {
        return new self($pesewas);
    }

    public function toCedis(): float
    {
        return $this->pesewas / 100;
    }

    public function plus(self $other): self
    {
        return new self($this->pesewas + $other->pesewas);
    }

    public function minus(self $other): self
    {
        return new self($this->pesewas - $other->pesewas);
    }

    public function format(): string
    {
        return 'GHS ' . number_format($this->toCedis(), 2);
    }

    public function __toString(): string
    {
        return $this->format();
    }
}
