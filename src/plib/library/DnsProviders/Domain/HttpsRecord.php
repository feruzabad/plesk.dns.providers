<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class HttpsRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly int $priority,
        public readonly DomainName $target,
        public readonly string $parameters,
        ?RecordOptions $options = null,
    ) {
        Assertion::range($priority, 0, 65535);
        Assertion::maxLength($parameters, 2048);

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::HTTPS;
    }

    protected function valueFingerprint(): string
    {
        return sprintf('%d|%s|%s', $this->priority, $this->target->value, $this->parameters);
    }
}
