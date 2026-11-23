<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, SyncRun>
 */
final class SyncRunCollection implements Countable, IteratorAggregate
{
    /** @var list<SyncRun> */
    private array $runs;

    public function __construct(SyncRun ...$runs)
    {
        $this->runs = array_values($runs);
    }

    public function count(): int
    {
        return count($this->runs);
    }

    public function isEmpty(): bool
    {
        return $this->runs === [];
    }

    /**
     * @return list<SyncRun>
     */
    public function all(): array
    {
        return $this->runs;
    }

    /**
     * @return Traversable<int, SyncRun>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->runs);
    }
}
