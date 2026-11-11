<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, CredentialField>
 */
final readonly class CredentialSchema implements Countable, IteratorAggregate
{
    /**
     * @param list<CredentialField> $fields
     */
    public function __construct(
        public ProviderId $providerId,
        public array $fields,
    ) {
    }

    public function field(string $key): ?CredentialField
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }

    public function count(): int
    {
        return count($this->fields);
    }

    /**
     * @return Traversable<int, CredentialField>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->fields);
    }
}
