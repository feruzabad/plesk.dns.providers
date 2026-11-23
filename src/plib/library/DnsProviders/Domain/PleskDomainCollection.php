<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, PleskDomain>
 */
final class PleskDomainCollection implements Countable, IteratorAggregate
{
    /** @var list<PleskDomain> */
    private array $domains;

    public function __construct(PleskDomain ...$domains)
    {
        $this->domains = array_values($domains);
    }

    public function find(DomainId $id): ?PleskDomain
    {
        foreach ($this->domains as $domain) {
            if ($domain->id->equals($id)) {
                return $domain;
            }
        }

        return null;
    }

    public function count(): int
    {
        return count($this->domains);
    }

    /**
     * @return list<PleskDomain>
     */
    public function all(): array
    {
        return $this->domains;
    }

    /**
     * @return Traversable<int, PleskDomain>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->domains);
    }
}
