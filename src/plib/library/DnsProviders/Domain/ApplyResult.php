<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class ApplyResult
{
    public function __construct(
        public int $created,
        public int $updated,
        public int $deleted,
        public int $unchanged,
        public RecordFailureCollection $failures,
    ) {
        Assertion::min($created, 0);
        Assertion::min($updated, 0);
        Assertion::min($deleted, 0);
        Assertion::min($unchanged, 0);
    }

    public static function empty(): self
    {
        return new self(0, 0, 0, 0, new RecordFailureCollection());
    }

    public function hasFailures(): bool
    {
        return !$this->failures->isEmpty();
    }
}
