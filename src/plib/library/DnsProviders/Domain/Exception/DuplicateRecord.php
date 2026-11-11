<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain\Exception;

use InvalidArgumentException;

final class DuplicateRecord extends InvalidArgumentException
{
    public static function forIdentity(string $identity): self
    {
        return new self(sprintf('Duplicate DNS record "%s".', $identity));
    }
}
