<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;

final readonly class CloudflareRecordListing
{
    /**
     * @param list<CloudflareDnsRecord> $records
     */
    public function __construct(
        public array $records,
        public UnsupportedRecordCollection $unsupported,
    ) {
    }
}
