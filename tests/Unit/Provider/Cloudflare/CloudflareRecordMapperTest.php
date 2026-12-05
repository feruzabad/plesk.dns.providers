<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Provider\Cloudflare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\CaaRecord;
use PleskExt\DnsProviders\Domain\CaaTag;
use PleskExt\DnsProviders\Domain\DomainName;
use PleskExt\DnsProviders\Domain\IpAddress;
use PleskExt\DnsProviders\Domain\MxRecord;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordOptions;
use PleskExt\DnsProviders\Domain\SrvRecord;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Provider\Cloudflare\CloudflareRecordMapper;

final class CloudflareRecordMapperTest extends TestCase
{
    private CloudflareRecordMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new CloudflareRecordMapper();
    }

    public function testProxyableARecordUsesAutomaticTtlWhenProxied(): void
    {
        $record = new ARecord(
            RecordName::fromString('www.example.com'),
            Ttl::seconds(300),
            IpAddress::fromString('192.0.2.10'),
            RecordOptions::empty()->withBool('proxied', true),
        );

        self::assertSame([
            'type' => 'A',
            'name' => 'www.example.com',
            'ttl' => 1,
            'proxied' => true,
            'content' => '192.0.2.10',
        ], $this->mapper->toPayload($record));
    }

    public function testMxRecordUsesPriorityField(): void
    {
        $record = new MxRecord(
            RecordName::fromString('example.com'),
            Ttl::auto(),
            10,
            DomainName::fromString('mail.example.com'),
        );

        self::assertSame([
            'type' => 'MX',
            'name' => 'example.com',
            'ttl' => 1,
            'content' => 'mail.example.com',
            'priority' => 10,
        ], $this->mapper->toPayload($record));
    }

    public function testSrvRecordUsesStructuredData(): void
    {
        $record = new SrvRecord(
            RecordName::fromString('_sip._tcp.example.com'),
            Ttl::auto(),
            0,
            5,
            5060,
            DomainName::fromString('sip.example.com'),
        );

        $payload = $this->mapper->toPayload($record);

        self::assertSame('SRV', $payload['type']);
        self::assertSame([
            'priority' => 0,
            'weight' => 5,
            'port' => 5060,
            'target' => 'sip.example.com',
        ], $payload['data']);
    }

    public function testCaaRecordUsesStructuredData(): void
    {
        $record = new CaaRecord(
            RecordName::fromString('example.com'),
            Ttl::auto(),
            0,
            CaaTag::Issue,
            'letsencrypt.org',
        );

        $payload = $this->mapper->toPayload($record);

        self::assertSame([
            'flags' => 0,
            'tag' => 'issue',
            'value' => 'letsencrypt.org',
        ], $payload['data']);
    }

    public function testTxtRecordRoundTrips(): void
    {
        $mapped = $this->mapper->toDomain([
            'id' => 'record-id',
            'type' => 'TXT',
            'name' => '_dmarc.example.com',
            'content' => 'v=DMARC1; p=quarantine',
            'ttl' => 300,
            'proxied' => false,
        ]);

        self::assertInstanceOf(TxtRecord::class, $mapped);
        self::assertSame('v=DMARC1; p=quarantine', $mapped->text);
        self::assertSame(300, $mapped->ttl->seconds);
    }

    public function testReadsTheValueOfAQuotedTxtRecord(): void
    {
        // The Cloudflare dashboard stores TXT content in quotes.
        $mapped = $this->mapper->toDomain([
            'id' => 'record-id',
            'type' => 'TXT',
            'name' => 'example.com',
            'content' => '"v=spf1 -all"',
            'ttl' => 1,
            'proxied' => false,
        ]);

        self::assertInstanceOf(TxtRecord::class, $mapped);
        self::assertSame('v=spf1 -all', $mapped->text);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function storedTxtContent(): iterable
    {
        yield 'unquoted' => ['v=spf1 -all', true];
        yield 'quoted' => ['"v=spf1 -all"', false];
        yield 'empty' => ['', false];
        // Quoting would make it longer than Cloudflare accepts.
        yield 'unquoted at the limit' => [str_repeat('ü', 2040), false];
    }

    #[DataProvider('storedTxtContent')]
    public function testTellsTxtContentInAnOldNotation(string $content, bool $drift): void
    {
        self::assertSame($drift, $this->mapper->hasFormatDrift([
            'id' => 'record-id',
            'type' => 'TXT',
            'name' => 'example.com',
            'content' => $content,
            'ttl' => 1,
        ]));
    }

    public function testQuotesATxtValue(): void
    {
        // Unquoted TXT content gets a notice in the Cloudflare dashboard.
        $record = new TxtRecord(RecordName::fromString('_dmarc.example.com'), Ttl::auto(), 'v=DMARC1; p=none');

        self::assertSame('"v=DMARC1; p=none"', $this->mapper->toPayload($record)['content']);
    }

    public function testQuotesATxtValueCloudflareWouldTrim(): void
    {
        $record = new TxtRecord(RecordName::fromString('_padded.example.com'), Ttl::auto(), '  padded  ');

        self::assertSame('"  padded  "', $this->mapper->toPayload($record)['content']);
    }

    public function testNullMxRoundTrips(): void
    {
        // As the Cloudflare dashboard stores the null MX of a parked domain.
        $mapped = $this->mapper->toDomain([
            'id' => 'record-id',
            'type' => 'MX',
            'name' => 'example.com',
            'content' => '.',
            'priority' => 0,
            'ttl' => 1,
            'proxied' => false,
        ]);

        self::assertInstanceOf(MxRecord::class, $mapped);
        self::assertTrue($mapped->exchange->isRoot());
        self::assertSame('.', $this->mapper->toPayload($mapped)['content']);
        self::assertSame(0, $this->mapper->toPayload($mapped)['priority']);
    }

    public function testUnsupportedTypeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->mapper->toDomain([
            'type' => 'LOC',
            'name' => 'example.com',
            'content' => '52 22 23.000 N 4 53 32.000 E -2.00m',
            'ttl' => 300,
        ]);
    }
}
