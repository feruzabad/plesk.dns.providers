<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class DomainName
{
    private const LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
    private const PATTERN = '/^(?:' . self::LABEL . '\.)*' . self::LABEL . '$/';

    private function __construct(
        public string $value,
    ) {
    }

    public static function fromString(string $value): self
    {
        $normalized = strtolower(rtrim(trim($value), '.'));

        Assertion::maxLength($normalized, 253);

        if ($normalized === '') {
            return self::root();
        }

        Assertion::regex($normalized, self::PATTERN);

        return new self($normalized);
    }

    public static function root(): self
    {
        return new self('.');
    }

    public function isRoot(): bool
    {
        return $this->value === '.';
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
