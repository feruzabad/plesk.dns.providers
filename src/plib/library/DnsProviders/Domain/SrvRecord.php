<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class SrvRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly int $priority,
        public readonly int $weight,
        public readonly int $port,
        public readonly DomainName $target,
        ?RecordOptions $options = null,
    ) {
        Assertion::range($priority, 0, 65535);
        Assertion::range($weight, 0, 65535);
        Assertion::range($port, 0, 65535);

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::SRV;
    }

    protected function valueFingerprint(): string
    {
        return sprintf('%d|%d|%d|%s', $this->priority, $this->weight, $this->port, $this->target->value);
    }
}
