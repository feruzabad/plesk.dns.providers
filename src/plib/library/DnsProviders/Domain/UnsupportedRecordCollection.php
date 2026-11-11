<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, UnsupportedRecord>
 */
final class UnsupportedRecordCollection implements Countable, IteratorAggregate
{
    /** @var list<UnsupportedRecord> */
    private array $records;

    public function __construct(UnsupportedRecord ...$records)
    {
        $this->records = array_values($records);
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
     * @return list<UnsupportedRecord>
     */
    public function all(): array
    {
        return $this->records;
    }

    /**
     * @return Traversable<int, UnsupportedRecord>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->records);
    }
}
