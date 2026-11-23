<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class ZoneName
{
    private const PATTERN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/';

    private function __construct(
        public string $value,
    ) {
    }

    public static function fromString(string $value): self
    {
        $normalized = strtolower(rtrim(trim($value), '.'));

        Assertion::regex($normalized, self::PATTERN);

        return new self($normalized);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function isApexOf(RecordName $recordName): bool
    {
        return $recordName->value === $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
