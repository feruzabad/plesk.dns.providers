<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;

final class TxtRecordTest extends TestCase
{
    public function testAcceptsAValueLongerThan2048Characters(): void
    {
        // Cloudflare stores values up to 4096 bytes in wire format; a limit
        // in the record itself would drop them before any provider is asked.
        $record = new TxtRecord(RecordName::fromString('_long.example.com'), Ttl::auto(), str_repeat('a', 4080));

        self::assertSame(4080, strlen($record->text));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function wireLengths(): iterable
    {
        yield 'empty value is one empty string' => ['', 1];
        yield 'one full string' => [str_repeat('a', 255), 256];
        yield 'second string starts at byte 256' => [str_repeat('a', 256), 258];
        yield 'sixteen strings fill 4096 bytes' => [str_repeat('a', 4080), 4096];
        yield 'multibyte characters count in bytes' => [str_repeat('ü', 128), 258];
    }

    #[DataProvider('wireLengths')]
    public function testWireLengthAddsALengthByteForEveryStringOf255Bytes(string $text, int $expected): void
    {
        $record = new TxtRecord(RecordName::fromString('_txt.example.com'), Ttl::auto(), $text);

        self::assertSame($expected, $record->wireLength());
    }
}
