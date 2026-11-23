<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class CaaRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly int $flags,
        public readonly CaaTag $tag,
        public readonly string $value,
        ?RecordOptions $options = null,
    ) {
        Assertion::range($flags, 0, 255);
        Assertion::maxLength($value, 255);

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::CAA;
    }

    protected function valueFingerprint(): string
    {
        return sprintf('%d|%s|%s', $this->flags, $this->tag->value, $this->value);
    }
}
