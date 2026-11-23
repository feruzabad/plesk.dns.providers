<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;
use InvalidArgumentException;

final class TlsaRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly int $usage,
        public readonly int $selector,
        public readonly int $matchingType,
        public readonly string $certificate,
        ?RecordOptions $options = null,
    ) {
        Assertion::range($usage, 0, 3);
        Assertion::range($selector, 0, 1);
        Assertion::range($matchingType, 0, 2);
        Assertion::maxLength($certificate, 256);
        Assertion::minLength($certificate, 2);
        Assertion::regex($certificate, '/^[0-9A-F]+$/');

        if (strlen($certificate) % 2 !== 0) {
            throw new InvalidArgumentException('A TLSA certificate must contain an even number of hexadecimal characters.');
        }

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::TLSA;
    }

    protected function valueFingerprint(): string
    {
        return sprintf('%d|%d|%d|%s', $this->usage, $this->selector, $this->matchingType, $this->certificate);
    }
}
