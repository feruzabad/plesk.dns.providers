<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, CloudflareError>
 */
final class CloudflareErrorCollection implements Countable, IteratorAggregate
{
    /** @var list<CloudflareError> */
    private array $errors;

    public function __construct(CloudflareError ...$errors)
    {
        $this->errors = array_values($errors);
    }

    public function count(): int
    {
        return count($this->errors);
    }

    public function isEmpty(): bool
    {
        return $this->errors === [];
    }

    public function first(): ?CloudflareError
    {
        return $this->errors[0] ?? null;
    }

    /**
     * @return list<CloudflareError>
     */
    public function all(): array
    {
        return $this->errors;
    }

    /**
     * @return Traversable<int, CloudflareError>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->errors);
    }
}
