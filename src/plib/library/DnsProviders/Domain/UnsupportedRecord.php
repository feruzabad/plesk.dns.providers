<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class UnsupportedRecord
{
    public function __construct(
        public RecordName $name,
        public string $recordType,
        public string $reason,
    ) {
        Assertion::notEmpty($recordType);
        Assertion::notEmpty($reason);
    }
}
