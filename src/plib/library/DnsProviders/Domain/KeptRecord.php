<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class KeptRecord
{
    public function __construct(
        public Record $record,
        public KeptReason $reason,
    ) {
    }
}
