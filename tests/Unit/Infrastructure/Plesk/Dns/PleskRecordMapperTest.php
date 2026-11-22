<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Infrastructure\Plesk\Dns;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\CaaRecord;
use PleskExt\DnsProviders\Domain\HttpsRecord;
use PleskExt\DnsProviders\Domain\MxRecord;
use PleskExt\DnsProviders\Domain\SrvRecord;
use PleskExt\DnsProviders\Domain\TlsaRecord;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskRecordMapper;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskRecordPayload;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskZonePayload;

final class PleskRecordMapperTest extends TestCase
{
    private PleskRecordMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new PleskRecordMapper();
    }

    public function testMapsMxPriorityFromOpt(): void
    {
        $record = $this->mapper->toDomain($this->payload('example.com.', 'MX', 'mail.example.com.', '10'));

        self::assertInstanceOf(MxRecord::class, $record);
        self::assertSame(10, $record->priority);
        self::assertSame('mail.example.com', $record->exchange->value);
        self::assertTrue($record->ttl->isAuto());
    }

    public function testMapsSrvFromOpt(): void
    {
        $record = $this->mapper->toDomain($this->payload('_sip._tcp.example.com.', 'SRV', 'sip.example.com.', '0 5 5060'));

        self::assertInstanceOf(SrvRecord::class, $record);
        self::assertSame(0, $record->priority);
        self::assertSame(5, $record->weight);
        self::assertSame(5060, $record->port);
    }

    public function testMapsCaaFromOpt(): void
    {
        $record = $this->mapper->toDomain($this->payload('example.com.', 'CAA', 'letsencrypt.org', '0 issue'));

        self::assertInstanceOf(CaaRecord::class, $record);
        self::assertSame(0, $record->flags);
        self::assertSame('issue', $record->tag->value);
        self::assertSame('letsencrypt.org', $record->value);
    }

    public function testMapsTlsaFromOpt(): void
    {
        $record = $this->mapper->toDomain($this->payload('_443._tcp.example.com.', 'TLSA', 'BBBB', '3 1 1'));

        self::assertInstanceOf(TlsaRecord::class, $record);
        self::assertSame(3, $record->usage);
        self::assertSame(1, $record->selector);
        self::assertSame(1, $record->matchingType);
    }

    public function testMapsHttpsTargetAndParameters(): void
    {
        $record = $this->mapper->toDomain($this->payload('example.com.', 'HTTPS', 'example.com. alpn=h2', '1'));

        self::assertInstanceOf(HttpsRecord::class, $record);
        self::assertSame(1, $record->priority);
        self::assertSame('example.com', $record->target->value);
        self::assertSame('alpn=h2', $record->parameters);
    }

    public function testPreservesExplicitTtl(): void
    {
        $record = $this->mapper->toDomain($this->payload('www.example.com.', 'A', '192.0.2.10', '', 600));

        self::assertSame(600, $record->ttl->seconds);
        self::assertFalse($record->ttl->isAuto());
    }

    public function testProxySettingMarksProxyableRecords(): void
    {
        $record = $this->mapper->toDomain(
            $this->payload('www.example.com.', 'A', '192.0.2.10'),
            new ProxyPolicy(true),
        );

        self::assertInstanceOf(ARecord::class, $record);
        self::assertTrue($record->options->bool('proxied'));
    }

    public function testProxySettingDoesNotAffectNonProxyableRecords(): void
    {
        $record = $this->mapper->toDomain(
            $this->payload('example.com.', 'TXT', 'value'),
            new ProxyPolicy(true),
        );

        self::assertFalse($record->options->has('proxied'));
    }

    public function testAZoneDoesNotProxyTheHostsItsMailAndNameServiceUse(): void
    {
        $record = static fn (string $host, string $type, string $value, string $opt = ''): array => [
            'host' => $host, 'displayHost' => $host, 'type' => $type, 'displayValue' => $value,
            'opt' => $opt, 'value' => $value, 'ttl' => null,
        ];
        $zone = PleskZonePayload::fromArray([
            'name' => 'example.com.',
            'displayName' => 'example.com.',
            'rr' => [
                $record('example.com.', 'MX', 'mail.example.com.', '10'),
                $record('example.com.', 'NS', 'ns1.example.com.'),
                $record('mail.example.com.', 'A', '192.0.2.11'),
                $record('ns1.example.com.', 'A', '192.0.2.12'),
                $record('www.example.com.', 'A', '192.0.2.10'),
                $record('shop.example.com.', 'CNAME', 'www.example.com.'),
            ],
        ], new ProxyPolicy(true, ['shop.example.com' => false]));
        $proxied = [];

        foreach ($zone->records as $mapped) {
            if ($mapped->options->has('proxied')) {
                $proxied[$mapped->name->value] = $mapped->options->bool('proxied');
            }
        }

        self::assertSame([
            'mail.example.com' => false,
            'ns1.example.com' => false,
            'www.example.com' => true,
            'shop.example.com' => false,
        ], $proxied);
    }

    public function testMapsANullMx(): void
    {
        // Plesk stores the null MX of a domain without mail as exchange ".".
        $record = $this->mapper->toDomain($this->payload('example.com.', 'MX', '.', '0'));

        self::assertInstanceOf(MxRecord::class, $record);
        self::assertSame(0, $record->priority);
        self::assertTrue($record->exchange->isRoot());
    }

    public function testAZoneReportsARecordItCannotReadButNotPlesksOwnEntries(): void
    {
        $record = static fn (string $host, string $type, string $value, string $opt = ''): array => [
            'host' => $host, 'displayHost' => $host, 'type' => $type, 'displayValue' => $value,
            'opt' => $opt, 'value' => $value, 'ttl' => null,
        ];
        $zone = PleskZonePayload::fromArray([
            'name' => 'example.com.',
            'displayName' => 'example.com.',
            'rr' => [
                $record('www.example.com.', 'A', '192.0.2.10'),
                $record('example.com.', 'MX', 'mail.example.com.', 'ten'),
                $record('example.com.', 'AXFR', '192.0.2.53'),
                $record('example.com.', 'master', '192.0.2.54'),
                $record('example.com.', 'none', ''),
            ],
        ]);

        self::assertCount(1, $zone->records);
        self::assertCount(1, $zone->unsupported);
        self::assertSame('MX', $zone->unsupported->all()[0]->recordType);
        self::assertSame('example.com', $zone->unsupported->all()[0]->name->value);
    }

    public function testRejectsMalformedMxPriority(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->mapper->toDomain($this->payload('example.com.', 'MX', 'mail.example.com.', 'not-a-number'));
    }

    public function testRejectsUnsupportedType(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->mapper->toDomain($this->payload('example.com.', 'AXFR', '', ''));
    }

    private function payload(string $host, string $type, string $value, string $opt = '', ?int $ttl = null): PleskRecordPayload
    {
        return new PleskRecordPayload($host, $host, $type, $value, $opt, $value, $ttl);
    }
}
