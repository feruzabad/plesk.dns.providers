<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, PleskBackendCommand>
 */
final class PleskBackendPayload implements Countable, IteratorAggregate
{
    /** @var list<PleskBackendCommand> */
    private array $commands;

    public function __construct(PleskBackendCommand ...$commands)
    {
        $this->commands = array_values($commands);
    }

    public function count(): int
    {
        return count($this->commands);
    }

    public function isEmpty(): bool
    {
        return $this->commands === [];
    }

    /**
     * @return list<PleskBackendCommand>
     */
    public function all(): array
    {
        return $this->commands;
    }

    /**
     * @return Traversable<int, PleskBackendCommand>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->commands);
    }
}
