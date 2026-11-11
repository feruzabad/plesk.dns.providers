<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<string, RecordType>
 */
final class RecordTypeSet implements Countable, IteratorAggregate
{
    /** @var array<string, RecordType> */
    private array $types;

    /**
     * @param iterable<RecordType> $types
     */
    private function __construct(iterable $types)
    {
        $this->types = [];

        foreach ($types as $type) {
            $this->types[$type->value] = $type;
        }
    }

    public static function fromTypes(RecordType ...$types): self
    {
        return new self($types);
    }

    public function contains(RecordType $type): bool
    {
        return array_key_exists($type->value, $this->types);
    }

    public function intersects(self $other): bool
    {
        foreach ($this->types as $type) {
            if ($other->contains($type)) {
                return true;
            }
        }

        return false;
    }

    public function count(): int
    {
        return count($this->types);
    }

    public function isEmpty(): bool
    {
        return $this->types === [];
    }

    /**
     * @return list<RecordType>
     */
    public function all(): array
    {
        return array_values($this->types);
    }

    /**
     * @return Traversable<string, RecordType>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->types);
    }
}
