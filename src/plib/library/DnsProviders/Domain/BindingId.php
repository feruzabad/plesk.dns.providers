<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use InvalidArgumentException;

final readonly class BindingId
{
    private function __construct(
        public int $value,
    ) {
    }

    public static function fromInt(int $value): self
    {
        if ($value < 1) {
            throw new InvalidArgumentException('A binding ID must be positive.');
        }

        return new self($value);
    }
}
