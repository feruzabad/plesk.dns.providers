<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain\Exception;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\RecordType;

final class UnsupportedRecordOption extends InvalidArgumentException
{
    public static function forRecord(string $option, RecordType $type): self
    {
        return new self(sprintf('Record option "%s" is not supported for %s records.', $option, $type->value));
    }
}
