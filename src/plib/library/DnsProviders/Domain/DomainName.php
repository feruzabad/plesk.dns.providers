<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class DomainName
{
    // Underscores are not valid in host names, but they are common in the
    // targets of CNAME records (Microsoft 365 DKIM, ACM validation) and of
    // other records, and both Plesk and the providers store them.
    private const LABEL = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?';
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
