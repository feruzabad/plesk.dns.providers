<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\IpAddress;

final class IpAddressTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function spellings(): iterable
    {
        yield 'leading zeros and upper case' => ['2001:0DB8:0000:0000:0000:0000:0000:0001', '2001:db8::1'];
        yield 'partly compressed' => ['2001:db8:0:0::1', '2001:db8::1'];
        yield 'already canonical' => ['2001:db8::1', '2001:db8::1'];
        yield 'surrounding space' => [' 2001:db8::a ', '2001:db8::a'];
        yield 'IPv4' => ['192.0.2.10', '192.0.2.10'];
    }

    #[DataProvider('spellings')]
    public function testUsesTheCanonicalForm(string $given, string $expected): void
    {
        self::assertSame($expected, IpAddress::fromString($given)->value);
    }

    public function testSpellingsOfOneAddressAreEqual(): void
    {
        self::assertTrue(
            IpAddress::fromString('2001:0db8::0001')->equals(IpAddress::fromString('2001:DB8::1')),
        );
    }
}
