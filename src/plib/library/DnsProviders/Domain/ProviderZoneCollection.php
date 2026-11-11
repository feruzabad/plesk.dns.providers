<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, ProviderZone>
 */
final class ProviderZoneCollection implements Countable, IteratorAggregate
{
    /** @var list<ProviderZone> */
    private array $zones;

    public function __construct(ProviderZone ...$zones)
    {
        $this->zones = array_values($zones);
    }

    public function findByName(ZoneName $name): ?ProviderZone
    {
        foreach ($this->zones as $zone) {
            if ($zone->name->equals($name)) {
                return $zone;
            }
        }

        return null;
    }

    public function count(): int
    {
        return count($this->zones);
    }

    /**
     * @return list<ProviderZone>
     */
    public function all(): array
    {
        return $this->zones;
    }

    /**
     * @return Traversable<int, ProviderZone>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->zones);
    }
}
