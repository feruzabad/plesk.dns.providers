<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class PtrRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly DomainName $target,
        ?RecordOptions $options = null,
    ) {
        Assertion::false($target->isRoot(), 'A PTR target cannot be the root.');

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::PTR;
    }

    protected function valueFingerprint(): string
    {
        return $this->target->value;
    }
}
