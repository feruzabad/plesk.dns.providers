<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class ARecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly IpAddress $address,
        ?RecordOptions $options = null,
    ) {
        Assertion::true($address->isV4(), 'An A record requires an IPv4 address.');

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::A;
    }

    protected function valueFingerprint(): string
    {
        return $this->address->value;
    }
}
