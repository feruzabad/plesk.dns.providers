<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, DomainName>
 */
final class NameserverSet implements Countable, IteratorAggregate
{
    /** @var list<DomainName> */
    private array $nameservers;

    public function __construct(DomainName ...$nameservers)
    {
        $this->nameservers = array_values($nameservers);
    }

    public function count(): int
    {
        return count($this->nameservers);
    }

    /**
     * @return list<DomainName>
     */
    public function all(): array
    {
        return $this->nameservers;
    }

    /**
     * @return Traversable<int, DomainName>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->nameservers);
    }
}
