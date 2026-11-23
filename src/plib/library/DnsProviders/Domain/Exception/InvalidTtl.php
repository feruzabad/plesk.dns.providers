<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain\Exception;

use InvalidArgumentException;

final class InvalidTtl extends InvalidArgumentException
{
    public static function autoNotAllowed(): self
    {
        return new self('Automatic TTL is not supported by this provider.');
    }

    public static function outOfRange(int $seconds, int $min, int $max): self
    {
        return new self(sprintf('TTL %d is outside the allowed range %d..%d.', $seconds, $min, $max));
    }
}
