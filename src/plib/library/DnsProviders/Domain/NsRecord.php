<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class NsRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly DomainName $nameserver,
        ?RecordOptions $options = null,
    ) {
        Assertion::false($nameserver->isRoot(), 'An NS target cannot be the root.');

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::NS;
    }

    protected function valueFingerprint(): string
    {
        return $this->nameserver->value;
    }
}
