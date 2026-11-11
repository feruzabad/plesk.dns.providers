<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, ProviderConnection>
 */
final class ConnectionCollection implements Countable, IteratorAggregate
{
    /** @var list<ProviderConnection> */
    private array $connections;

    public function __construct(ProviderConnection ...$connections)
    {
        $this->connections = array_values($connections);
    }

    public function find(ConnectionId $id): ?ProviderConnection
    {
        foreach ($this->connections as $connection) {
            if ($connection->id->equals($id)) {
                return $connection;
            }
        }

        return null;
    }

    public function count(): int
    {
        return count($this->connections);
    }

    public function isEmpty(): bool
    {
        return $this->connections === [];
    }

    /**
     * @return list<ProviderConnection>
     */
    public function all(): array
    {
        return $this->connections;
    }

    /**
     * @return Traversable<int, ProviderConnection>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->connections);
    }
}
