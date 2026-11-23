<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, ProviderAccount>
 */
final class ProviderAccountCollection implements Countable, IteratorAggregate
{
    /** @var list<ProviderAccount> */
    private array $accounts;

    public function __construct(ProviderAccount ...$accounts)
    {
        $this->accounts = array_values($accounts);
    }

    public function find(ProviderAccountId $id): ?ProviderAccount
    {
        foreach ($this->accounts as $account) {
            if ($account->id->equals($id)) {
                return $account;
            }
        }

        return null;
    }

    public function count(): int
    {
        return count($this->accounts);
    }

    /**
     * @return list<ProviderAccount>
     */
    public function all(): array
    {
        return $this->accounts;
    }

    /**
     * @return Traversable<int, ProviderAccount>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->accounts);
    }
}
