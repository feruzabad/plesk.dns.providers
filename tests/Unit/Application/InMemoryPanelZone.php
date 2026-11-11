<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\Zone;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use PleskExt\DnsProviders\Port\DnsZoneWriter;
use PleskExt\DnsProviders\Port\Exception\ZoneWriteFailed;

/**
 * A panel zone that, like Plesk, has no per-record options and may refuse a
 * record.
 */
final class InMemoryPanelZone implements DnsZoneRepository, DnsZoneWriter
{
    /** @var array<string, Record> */
    private array $records = [];

    /** @var list<string> */
    public array $log = [];

    /** @var list<string> record names the panel refuses to add */
    public array $rejectedNames = [];

    public function __construct(Record ...$records)
    {
        foreach ($records as $record) {
            $this->records[$record->identityKey()] = $record;
        }
    }

    public function load(ZoneName $name, bool $proxyWebRecords = false): Zone
    {
        return new Zone($name, RecordSet::fromIterable(array_map(
            static fn (Record $record): Record => RecordFactory::withProxy($record, $proxyWebRecords),
            array_values($this->records),
        )));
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
