<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;
use InvalidArgumentException;

final class DsRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly int $keyTag,
        public readonly int $algorithm,
        public readonly int $digestType,
        public readonly string $digest,
        ?RecordOptions $options = null,
    ) {
        Assertion::range($keyTag, 0, 65535);
        Assertion::range($algorithm, 0, 255);
        Assertion::range($digestType, 0, 255);
        Assertion::maxLength($digest, 128);
        Assertion::minLength($digest, 32);
        Assertion::regex($digest, '/^[0-9A-F]+$/');

        if (strlen($digest) % 2 !== 0) {
            throw new InvalidArgumentException('A DS digest must contain an even number of hexadecimal characters.');
        }

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::DS;
    }

    protected function valueFingerprint(): string
    {
        return sprintf('%d|%d|%d|%s', $this->keyTag, $this->algorithm, $this->digestType, $this->digest);
    }
}
