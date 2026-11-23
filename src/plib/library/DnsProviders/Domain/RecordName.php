<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class RecordName
{
    private const LABEL = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?';
    private const PATTERN = '/^(?:\*\.)?(?:' . self::LABEL . '\.)*' . self::LABEL . '$/';

    private function __construct(
        public string $value,
    ) {
    }

    public static function fromString(string $value): self
    {
        $normalized = strtolower(rtrim(trim($value), '.'));

        Assertion::maxLength($normalized, 253);
        Assertion::regex($normalized, self::PATTERN);

        return new self($normalized);
    }

    public function isWildcard(): bool
    {
        return str_starts_with($this->value, '*.');
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
