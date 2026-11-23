<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain\Exception;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\ProviderId;

final class RecordTooLong extends InvalidArgumentException
{
    public static function txt(int $wireLength, int $maximum, ProviderId $provider): self
    {
        return new self(sprintf(
            'The TXT value is %d bytes long in wire format; provider "%s" accepts at most %d.',
            $wireLength,
            $provider->value,
            $maximum,
        ));
    }
}
