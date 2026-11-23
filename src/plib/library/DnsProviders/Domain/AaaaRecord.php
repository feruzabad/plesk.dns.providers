<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class AaaaRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly IpAddress $address,
        ?RecordOptions $options = null,
    ) {
        Assertion::true($address->isV6(), 'An AAAA record requires an IPv6 address.');

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::AAAA;
    }

    protected function valueFingerprint(): string
    {
        return $this->address->value;
    }
}
