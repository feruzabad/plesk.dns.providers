<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class MxRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly int $priority,
        public readonly DomainName $exchange,
        ?RecordOptions $options = null,
    ) {
        Assertion::range($priority, 0, 65535);
        // RFC 7505: "MX 0 ." says that the domain accepts no mail.
        Assertion::true(
            !$exchange->isRoot() || $priority === 0,
            'An MX exchange can only be the root in a null MX with priority 0.',
        );

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::MX;
    }

    protected function valueFingerprint(): string
    {
        return sprintf('%d|%s', $this->priority, $this->exchange->value);
    }
}
