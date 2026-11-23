<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use InvalidArgumentException;

final class Secret
{
    private function __construct(
        private readonly string $value,
    ) {
    }

    public static function fromString(#[\SensitiveParameter] string $value): self
    {
        if ($value === '') {
            throw new InvalidArgumentException('A secret cannot be empty.');
        }

        return new self($value);
    }

    public function reveal(): string
    {
        return $this->value;
    }

    /**
     * @return array{value: string}
     */
    public function __debugInfo(): array
    {
        return ['value' => '[REDACTED]'];
    }

    public function __toString(): string
    {
        return '[REDACTED]';
    }
}
