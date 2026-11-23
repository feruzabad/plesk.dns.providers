<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class ZoneSnapshot
{
    public function __construct(
        public RecordSet $records,
        public UnsupportedRecordCollection $unsupported,
    ) {
    }
}
