<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use PleskExt\DnsProviders\Domain\Record;

final readonly class CloudflareDnsRecord
{
    /**
     * @param bool $formatDrift whether the stored content is in a notation
     *                          the extension no longer writes, so the record
     *                          is rewritten although its value is the same
     */
    public function __construct(
        public string $id,
        public Record $record,
        public bool $formatDrift = false,
    ) {
    }
}
