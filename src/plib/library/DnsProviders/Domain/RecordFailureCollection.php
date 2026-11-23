<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, RecordFailure>
 */
final class RecordFailureCollection implements Countable, IteratorAggregate
{
    /** @var list<RecordFailure> */
    private array $failures;

    public function __construct(RecordFailure ...$failures)
    {
        $this->failures = array_values($failures);
    }

    public function count(): int
    {
        return count($this->failures);
    }

    public function isEmpty(): bool
    {
        return $this->failures === [];
    }

    /**
     * @return list<RecordFailure>
     */
    public function all(): array
    {
        return $this->failures;
    }

    /**
     * @return Traversable<int, RecordFailure>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->failures);
    }
}
