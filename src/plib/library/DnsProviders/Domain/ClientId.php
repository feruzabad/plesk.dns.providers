<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use InvalidArgumentException;

final readonly class ClientId
{
    private function __construct(
        public int $value,
    ) {
    }

    public static function fromInt(int $value): self
    {
        if ($value < 1) {
            throw new InvalidArgumentException('A Plesk client ID must be positive.');
        }

        return new self($value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
