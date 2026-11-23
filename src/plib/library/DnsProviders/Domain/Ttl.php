<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class Ttl
{
    private function __construct(
        public ?int $seconds,
    ) {
    }

    public static function auto(): self
    {
        return new self(null);
    }

    public static function seconds(int $seconds): self
    {
        Assertion::range($seconds, 1, 2147483647);

        return new self($seconds);
    }

    public static function fromPlesk(?int $seconds): self
    {
        if ($seconds === null || $seconds === 0) {
            return self::auto();
        }

        return self::seconds($seconds);
    }

    public function isAuto(): bool
    {
        return $this->seconds === null;
    }

    public function secondsOr(int $fallback): int
    {
        return $this->seconds ?? $fallback;
    }

    public function equals(self $other): bool
    {
        return $this->seconds === $other->seconds;
    }

    public function fingerprint(): string
    {
        return $this->seconds === null ? 'auto' : (string) $this->seconds;
    }
}
