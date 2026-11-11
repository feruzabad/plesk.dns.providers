<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, DomainBinding>
 */
final class BindingCollection implements Countable, IteratorAggregate
{
    /** @var list<DomainBinding> */
    private array $bindings;

    public function __construct(DomainBinding ...$bindings)
    {
        $this->bindings = array_values($bindings);
    }

    public function findByDomainId(DomainId $domainId): ?DomainBinding
    {
        foreach ($this->bindings as $binding) {
            if ($binding->domainId->equals($domainId)) {
                return $binding;
            }
        }

        return null;
    }

    public function count(): int
    {
        return count($this->bindings);
    }

    /**
     * @return list<DomainBinding>
     */
    public function all(): array
    {
        return $this->bindings;
    }

    /**
     * @return Traversable<int, DomainBinding>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->bindings);
    }
}
