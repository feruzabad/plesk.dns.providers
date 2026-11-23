<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class CnameRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly DomainName $target,
        ?RecordOptions $options = null,
    ) {
        Assertion::false($target->isRoot(), 'A CNAME target cannot be the root.');

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::CNAME;
    }

    protected function valueFingerprint(): string
    {
        return $this->target->value;
    }
}
