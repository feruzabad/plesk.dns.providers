<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use PleskExt\DnsProviders\Domain\Exception\DuplicateRecord;
use Traversable;

/**
 * @implements IteratorAggregate<string, Record>
 */
final class RecordSet implements Countable, IteratorAggregate
{
    /** @var array<string, Record> */
    private array $records;

    /**
     * @param iterable<Record> $records
     */
    private function __construct(iterable $records)
    {
        $this->records = [];

        foreach ($records as $record) {
            $identity = $record->identityKey();

            if (array_key_exists($identity, $this->records)) {
                throw DuplicateRecord::forIdentity($identity);
            }

            $this->records[$identity] = $record;
        }
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public static function fromRecords(Record ...$records): self
    {
        return new self($records);
    }

    /**
     * @param iterable<Record> $records
     */
    public static function fromIterable(iterable $records): self
    {
        return new self($records);
    }

    public function add(Record $record): self
    {
        return new self([...$this->records, $record]);
    }

    public function merge(self $other): self
    {
        return new self([...$this->records, ...$other->records]);
    }

    public function without(Record $record): self
    {
        $records = $this->records;
        unset($records[$record->identityKey()]);

        return new self($records);
    }

    public function filter(RecordType $type): self
    {
        return new self(array_filter(
            $this->records,
            static fn (Record $record): bool => $record->type() === $type
        ));
    }

    /**
     * The apex NS records belong to whoever hosts the zone and are never
     * reconciled or imported.
     */
    public function withoutApexNameservers(ZoneName $zone): self
    {
        return new self(array_filter(
            $this->records,
            static fn (Record $record): bool => !($record->type() === RecordType::NS && $zone->isApexOf($record->name))
        ));
    }

    /**
     * Address records that Plesk created as glue for its own apex name
     * servers. They cannot be deleted while the apex NS records point at
     * them, and the provider has its own name servers.
     */
    public function withoutNameserverGlue(ZoneName $zone): self
    {
        return $this->withoutAddressRecordsAt($this->apexNameserverNames($zone));
    }

    /**
     * @param list<string> $names
     */
    public function withoutAddressRecordsAt(array $names): self
    {
        if ($names === []) {
            return $this;
        }

        $lookup = array_fill_keys($names, true);

        return new self(array_filter(
            $this->records,
            static fn (Record $record): bool => !(
                ($record instanceof ARecord || $record instanceof AaaaRecord)
                && array_key_exists($record->name->value, $lookup)
            )
        ));
    }

    /**
     * @return list<string> the target names of the apex NS records
     */
    public function apexNameserverNames(ZoneName $zone): array
    {
        $names = [];

        foreach ($this->records as $record) {
            if ($record instanceof NsRecord && $zone->isApexOf($record->name)) {
                $names[$record->nameserver->value] = true;
            }
        }

        return array_keys($names);
    }

    public function contains(Record $record): bool
    {
        return array_key_exists($record->identityKey(), $this->records);
    }

    public function count(): int
    {
        return count($this->records);
    }

    public function isEmpty(): bool
    {
        return $this->records === [];
    }

    /**
     * @return list<Record>
     */
    public function all(): array
    {
        return array_values($this->records);
    }

    /**
     * @return array<string, Record>
     */
    public function indexed(): array
    {
        return $this->records;
    }

    /**
     * @return Traversable<string, Record>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->records);
    }
}
