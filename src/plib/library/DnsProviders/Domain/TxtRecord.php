<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final class TxtRecord extends Record
{
    /**
     * The data of one DNS record is at most 65535 bytes long. Providers may
     * accept less; they say so in their capabilities.
     */
    private const MAX_WIRE_LENGTH = 65535;

    private const STRING_LENGTH = 255;

    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly string $text,
        ?RecordOptions $options = null,
    ) {
        Assertion::false(str_contains($text, "\0"), 'A TXT value cannot contain a NUL byte.');
        Assertion::max(
            self::wireLengthOf($text),
            self::MAX_WIRE_LENGTH,
            sprintf('A TXT value is at most %d bytes long in wire format.', self::MAX_WIRE_LENGTH),
        );

        parent::__construct($name, $ttl, $options);
    }

    public function type(): RecordType
    {
        return RecordType::TXT;
    }

    /**
     * The length of the value in DNS wire format: strings of at most 255
     * bytes, each preceded by a length byte.
     */
    public function wireLength(): int
    {
        return self::wireLengthOf($this->text);
    }

    private static function wireLengthOf(string $text): int
    {
        $bytes = strlen($text);

        return $bytes + max(1, intdiv($bytes + self::STRING_LENGTH - 1, self::STRING_LENGTH));
    }

    protected function valueFingerprint(): string
    {
        return $this->text;
    }
}
