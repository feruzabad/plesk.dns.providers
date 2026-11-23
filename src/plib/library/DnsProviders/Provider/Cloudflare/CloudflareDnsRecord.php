<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use PleskExt\DnsProviders\Domain\Record;

final readonly class CloudflareDnsRecord
{
    public function __construct(
        public string $id,
        public Record $record,
    ) {
    }
}
