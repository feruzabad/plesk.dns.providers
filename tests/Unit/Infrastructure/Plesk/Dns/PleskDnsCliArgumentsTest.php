<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Infrastructure\Plesk\Dns;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\AaaaRecord;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\CaaRecord;
use PleskExt\DnsProviders\Domain\CaaTag;
use PleskExt\DnsProviders\Domain\CnameRecord;
use PleskExt\DnsProviders\Domain\DomainName;
use PleskExt\DnsProviders\Domain\DsRecord;
use PleskExt\DnsProviders\Domain\HttpsRecord;
use PleskExt\DnsProviders\Domain\IpAddress;
use PleskExt\DnsProviders\Domain\MxRecord;
use PleskExt\DnsProviders\Domain\NsRecord;
use PleskExt\DnsProviders\Domain\PtrRecord;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\SrvRecord;
use PleskExt\DnsProviders\Domain\TlsaRecord;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskDnsCliArguments;

final class PleskDnsCliArgumentsTest extends TestCase
{
    private const DIGEST = '1F987CC6583E92DF0890718C42A8BD1A8B38B1A5F0B4A7E2B6C1D9E8F7A6B5C4';

    /**
     * @param list<string> $expected
     */
    #[DataProvider('records')]
    public function testBuildsTheArgumentsPleskAccepts(Record $record, array $expected): void
    {
        self::assertSame($expected, PleskDnsCliArguments::forRecord(ZoneName::fromString('example.com'), $record));
    }

    /**
     * @return iterable<string, array{Record, list<string>}>
     */
    public static function records(): iterable
    {
        $ttl = Ttl::auto();
        $name = static fn (string $value): RecordName => RecordName::fromString($value);
        $host = static fn (string $value): DomainName => DomainName::fromString($value);

        yield 'A at the apex' => [
            new ARecord($name('example.com'), $ttl, IpAddress::fromString('192.0.2.1')),
            ['-a', '', '-ip', '192.0.2.1'],
        ];
        yield 'wildcard A' => [
            new ARecord($name('*.example.com'), $ttl, IpAddress::fromString('192.0.2.1')),
            ['-a', '*', '-ip', '192.0.2.1'],
        ];
        yield 'AAAA' => [
            new AaaaRecord($name('api.example.com'), $ttl, IpAddress::fromString('2001:db8::1')),
            ['-aaaa', 'api', '-ip', '2001:db8::1'],
        ];
        yield 'CNAME' => [
            new CnameRecord($name('shop.eu.example.com'), $ttl, $host('target.example.net')),
            ['-cname', 'shop.eu', '-canonical', 'target.example.net'],
        ];
        yield 'delegation NS' => [
            new NsRecord($name('sub.example.com'), $ttl, $host('ns1.example.net')),
            ['-ns', 'sub', '-nameserver', 'ns1.example.net'],
        ];
        yield 'MX' => [
            new MxRecord($name('example.com'), $ttl, 20, $host('mx1.example.net')),
            ['-mx', '', '-mailexchanger', 'mx1.example.net', '-priority', '20'],
        ];
        // Plesk 18.0.82 understood "-mailexchanger ." as a null MX (it refuses
        // one while other MX records exist).
        yield 'null MX' => [
            new MxRecord($name('example.com'), $ttl, 0, $host('.')),
            ['-mx', '', '-mailexchanger', '.', '-priority', '0'],
        ];
        yield 'TXT' => [
            new TxtRecord($name('_dmarc.example.com'), $ttl, 'v=DMARC1; p=none'),
            ['-txt', 'v=DMARC1; p=none', '-domain', '_dmarc'],
        ];
        yield 'DS' => [
            new DsRecord($name('sub.example.com'), $ttl, 2371, 13, 2, self::DIGEST),
            ['-ds', '2371 13 2 ' . self::DIGEST, '-domain', 'sub'],
        ];
        yield 'CAA' => [
            new CaaRecord($name('example.com'), $ttl, 0, CaaTag::fromString('issue'), 'letsencrypt.org'),
            ['-caa', 'letsencrypt.org', '-domain', '', '-tag', 'issue'],
        ];
        yield 'SRV at the apex' => [
            new SrvRecord($name('_xmpp._tcp.example.com'), $ttl, 5, 6, 5222, $host('xmpp.example.net')),
            [
                '-srv', '', '-srv-priority', '5', '-srv-weight', '6', '-srv-port', '5222',
                '-srv-protocol', 'tcp', '-srv-service', 'xmpp', '-srv-target-host', 'xmpp.example.net',
            ],
        ];
        yield 'SRV on a subdomain' => [
            new SrvRecord($name('_svc._udp.deep.example.com'), $ttl, 1, 2, 80, $host('t.example.net')),
            [
                '-srv', 'deep', '-srv-priority', '1', '-srv-weight', '2', '-srv-port', '80',
                '-srv-protocol', 'udp', '-srv-service', 'svc', '-srv-target-host', 't.example.net',
            ],
        ];
        yield 'TLSA' => [
            new TlsaRecord($name('_25._tcp.mail.example.com'), $ttl, 3, 1, 1, self::DIGEST),
            [
                '-tlsa', 'mail', '-tlsa-port', '25', '-tlsa-protocol', 'tcp', '-tlsa-usage', '3',
                '-tlsa-selector', '1', '-tlsa-matching', '1', '-tlsa-cert-data', self::DIGEST,
            ],
        ];
        yield 'HTTPS' => [
            new HttpsRecord($name('example.com'), $ttl, 1, $host('svc.example.net'), 'alpn="h3,h2" port=8443'),
            [
                '-https', '', '-https-priority', '1', '-https-target-host', 'svc.example.net',
                '-https-protocols', 'h3,h2', '-https-target-port', '8443',
            ],
        ];
    }

    public function testAddsTheTtlOnlyWhenItIsExplicit(): void
    {
        $name = RecordName::fromString('www.example.com');
        $ip = IpAddress::fromString('192.0.2.1');

        self::assertSame([], PleskDnsCliArguments::ttl(new ARecord($name, Ttl::auto(), $ip)));
        self::assertSame(['-ttl', '300'], PleskDnsCliArguments::ttl(new ARecord($name, Ttl::seconds(300), $ip)));
    }

    #[DataProvider('unwritableRecords')]
    public function testRejectsWhatPleskCannotStoreExactly(Record $record): void
    {
        $this->expectException(InvalidArgumentException::class);

        PleskDnsCliArguments::forRecord(ZoneName::fromString('example.com'), $record);
    }

    /**
     * @return iterable<string, array{Record}>
     */
    public static function unwritableRecords(): iterable
    {
        $ttl = Ttl::auto();
        $name = static fn (string $value): RecordName => RecordName::fromString($value);
        $host = static fn (string $value): DomainName => DomainName::fromString($value);

        yield 'record of another zone' => [new ARecord($name('www.example.org'), $ttl, IpAddress::fromString('192.0.2.1'))];
        yield 'name that only ends like the zone' => [new ARecord($name('notexample.com'), $ttl, IpAddress::fromString('192.0.2.1'))];
        yield 'critical CAA' => [new CaaRecord($name('example.com'), $ttl, 128, CaaTag::fromString('issue'), 'ca.example')];
        yield 'SRV without service labels' => [new SrvRecord($name('sip.example.com'), $ttl, 1, 1, 5060, $host('t.example.net'))];
        yield 'TLSA without a port' => [new TlsaRecord($name('_smtp._tcp.example.com'), $ttl, 3, 1, 1, self::DIGEST)];
        yield 'HTTPS with an unknown parameter' => [new HttpsRecord($name('example.com'), $ttl, 1, $host('svc.example.net'), 'ech=AAAA')];
        yield 'PTR' => [new PtrRecord($name('1.example.com'), $ttl, $host('host.example.net'))];
    }
}
