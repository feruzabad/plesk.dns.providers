<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Domain;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\AaaaRecord;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\DomainName;
use PleskExt\DnsProviders\Domain\IpAddress;
use PleskExt\DnsProviders\Domain\NsRecord;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordOptions;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\RecordSetDiff;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\ZoneName;

final class RecordSetDiffTest extends TestCase
{
    public function testSeparatesCreatesUpdatesAndDeletes(): void
    {
        $desired = RecordSet::fromRecords(
            $this->a('same.example.com', '192.0.2.1'),
            $this->a('ttl.example.com', '192.0.2.2', Ttl::seconds(300)),
            $this->a('proxied.example.com', '192.0.2.3', null, true),
            $this->a('new.example.com', '192.0.2.4'),
        );
        $current = RecordSet::fromRecords(
            $this->a('same.example.com', '192.0.2.1'),
            $this->a('ttl.example.com', '192.0.2.2'),
            $this->a('proxied.example.com', '192.0.2.3'),
            $this->a('gone.example.com', '192.0.2.5'),
        );

        $diff = RecordSetDiff::between($desired, $current);

        self::assertSame(['new.example.com'], $this->names($diff->toCreate));
        self::assertSame(['ttl.example.com', 'proxied.example.com'], $this->names($diff->toUpdate));
        self::assertSame(['gone.example.com'], $this->names($diff->toDelete));
        self::assertSame(1, $diff->unchanged);
        self::assertFalse($diff->isEmpty());
    }

    public function testAChangedValueIsADeleteAndACreate(): void
    {
        $diff = RecordSetDiff::between(
            RecordSet::fromRecords($this->a('www.example.com', '192.0.2.9')),
            RecordSet::fromRecords($this->a('www.example.com', '192.0.2.1')),
        );

        self::assertCount(1, $diff->toCreate);
        self::assertCount(1, $diff->toDelete);
        self::assertSame([], $diff->toUpdate);
    }

    public function testEqualSetsProduceAnEmptyDiff(): void
    {
        $set = RecordSet::fromRecords($this->a('www.example.com', '192.0.2.1'));

        self::assertTrue(RecordSetDiff::between($set, $set)->isEmpty());
    }

    public function testApexNameserversCanBeExcluded(): void
    {
        $zone = ZoneName::fromString('example.com');
        $set = RecordSet::fromRecords(
            new NsRecord(RecordName::fromString('example.com'), Ttl::auto(), DomainName::fromString('ns1.host.test')),
            new NsRecord(RecordName::fromString('sub.example.com'), Ttl::auto(), DomainName::fromString('ns1.other.test')),
            $this->a('example.com', '192.0.2.1'),
        );

        $names = [];

        foreach ($set->withoutApexNameservers($zone) as $record) {
            $names[] = $record->type()->value . ' ' . $record->name->value;
        }

        self::assertSame(['NS sub.example.com', 'A example.com'], $names);
    }

    public function testNameserverGlueIsExcludedWithTheApexNameservers(): void
    {
        $zone = ZoneName::fromString('example.com');
        $set = RecordSet::fromRecords(
            new NsRecord(RecordName::fromString('example.com'), Ttl::auto(), DomainName::fromString('ns1.example.com')),
            $this->a('ns1.example.com', '192.0.2.1'),
            new AaaaRecord(
                RecordName::fromString('ns1.example.com'),
                Ttl::auto(),
                IpAddress::fromString('2001:db8::1'),
            ),
            $this->a('www.example.com', '192.0.2.2'),
        );

        self::assertSame(['ns1.example.com'], $set->apexNameserverNames($zone));

        $names = [];

        foreach ($set->withoutNameserverGlue($zone) as $record) {
            $names[] = $record->type()->value . ' ' . $record->name->value;
        }

        self::assertSame(['NS example.com', 'A www.example.com'], $names);
    }

    private function a(string $name, string $ip, ?Ttl $ttl = null, bool $proxied = false): ARecord
    {
        return new ARecord(
            RecordName::fromString($name),
            $ttl ?? Ttl::auto(),
            IpAddress::fromString($ip),
            RecordOptions::fromArray(['proxied' => $proxied]),
        );
    }

    /**
     * @param list<\PleskExt\DnsProviders\Domain\Record> $records
     * @return list<string>
     */
    private function names(array $records): array
    {
        return array_map(static fn ($record): string => $record->name->value, $records);
    }
}
