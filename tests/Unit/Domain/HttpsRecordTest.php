<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Domain;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\DomainName;
use PleskExt\DnsProviders\Domain\HttpsRecord;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\Ttl;

final class HttpsRecordTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function parameters(): iterable
    {
        yield 'none' => ['', ''];
        yield 'unquoted' => ['alpn=h2,h3 port=8443', 'alpn=h2,h3 port=8443'];
        yield 'quoted by the provider' => ['alpn="h2,h3" port="8443"', 'alpn=h2,h3 port=8443'];
        yield 'another order' => ['port="8443" alpn="h3"', 'alpn=h3 port=8443'];
        yield 'flag with an empty value' => ['no-default-alpn="" alpn="h2"', 'alpn=h2 no-default-alpn'];
        yield 'bare flag' => ['alpn=h2 no-default-alpn', 'alpn=h2 no-default-alpn'];
        yield 'hints' => [
            'ipv6hint="2001:db8::1" ipv4hint="192.0.2.1,192.0.2.2"',
            'ipv4hint=192.0.2.1,192.0.2.2 ipv6hint=2001:db8::1',
        ];
        yield 'upper-case key and extra spaces' => ['  ALPN=h2   port=443 ', 'alpn=h2 port=443'];
        yield 'unregistered keys last' => ['key65000=x zzz=1 alpn=h2 key7=y', 'alpn=h2 key7=y key65000=x zzz=1'];
        yield 'value that needs quotes' => ['zzz="a b"', 'zzz="a b"'];
    }

    #[DataProvider('parameters')]
    public function testParametersAreStoredInCanonicalForm(string $given, string $canonical): void
    {
        self::assertSame($canonical, $this->record($given)->parameters);
    }

    public function testEqualParametersWrittenDifferentlyAreTheSameRecord(): void
    {
        self::assertSame(
            $this->record('alpn=h2,h3 port=8443')->identityKey(),
            $this->record('port="8443" alpn="h2,h3"')->identityKey(),
        );
    }

    public function testRejectsARepeatedKey(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->record('alpn=h2 alpn=h3');
    }

    public function testRejectsMalformedParameters(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->record('alpn="h2');
    }

    private function record(string $parameters): HttpsRecord
    {
        return new HttpsRecord(
            RecordName::fromString('www.example.com'),
            Ttl::auto(),
            1,
            DomainName::fromString('svc.example.net'),
            $parameters,
        );
    }
}
