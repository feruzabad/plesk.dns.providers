<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class RecordFailure
{
    public function __construct(
        public Record $record,
        public string $reason,
        public bool $retryable,
    ) {
        Assertion::notEmpty($reason);
    }
}
