<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

/**
 * A host name of a zone that can be proxied, with its address records.
 */
final readonly class ProxyHost
{
    /**
     * @param list<Record> $records the A, AAAA, and CNAME records of the name
     * @param bool $protected mail or name service depends on this name
     */
    public function __construct(
        public RecordName $name,
        public array $records,
        public bool $proxied,
        public bool $protected,
    ) {
    }
}
