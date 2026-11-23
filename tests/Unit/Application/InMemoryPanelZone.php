<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\UnsupportedRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;
use PleskExt\DnsProviders\Domain\Zone;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use PleskExt\DnsProviders\Port\DnsZoneWriter;
use PleskExt\DnsProviders\Port\Exception\ZoneWriteFailed;

/**
 * A panel zone that, like Plesk, stores no proxy state itself and may refuse a
 * record.
 */
final class InMemoryPanelZone implements DnsZoneRepository, DnsZoneWriter
{
    /** @var array<string, Record> */
    private array $records = [];

    /** @var list<string> */
    public array $log = [];

    /** @var list<string> host names mail or name service depends on */
    public array $serviceHosts = [];

    /** @var list<string> record names the panel refuses to add */
    public array $rejectedNames = [];

    /** @var list<UnsupportedRecord> records the panel holds that cannot be read */
    public array $unreadable = [];

    public function __construct(Record ...$records)
    {
        foreach ($records as $record) {
            $this->records[$record->identityKey()] = $record;
        }
    }

    public function load(ZoneName $name, ?ProxyPolicy $proxy = null): Zone
    {
        $proxy = ($proxy ?? new ProxyPolicy())->protecting(...$this->serviceHosts);

        return new Zone(
            $name,
            RecordSet::fromIterable(array_map(
                static fn (Record $record): Record => RecordFactory::withProxy($record, $proxy->isProxied($record->name)),
                array_values($this->records),
            )),
            new UnsupportedRecordCollection(...$this->unreadable),
        );
    }

    public function add(ZoneName $zone, Record $record): void
    {
        if (in_array($record->name->value, $this->rejectedNames, true)) {
            throw new ZoneWriteFailed('The panel rejected ' . $record->name->value);
        }

        $this->records[$record->identityKey()] = $record;
        $this->log[] = 'add ' . $record->type()->value . ' ' . $record->name->value;
    }

    public function remove(ZoneName $zone, Record $record): void
    {
        unset($this->records[$record->identityKey()]);
        $this->log[] = 'remove ' . $record->type()->value . ' ' . $record->name->value;
    }
}
