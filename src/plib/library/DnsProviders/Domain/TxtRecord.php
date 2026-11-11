<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class TxtRecord extends Record
{
    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly string $text,
        ?RecordOptions $options = null,
    ) {
        Assertion::maxLength($text, 2048);
        Assertion::false(str_contains($text, "\0"), 'A TXT value cannot contain a NUL byte.');

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::TXT;
    }

    protected function valueFingerprint(): string
    {
        return $this->text;
    }
}
