<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain\Exception;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\RecordType;

final class UnsupportedRecordType extends InvalidArgumentException
{
    public static function forPlesk(string $type): self
    {
        return new self(sprintf('Unsupported Plesk record type "%s".', $type));
    }

    public static function forCloudflare(string $type): self
    {
        return new self(sprintf('Unsupported Cloudflare record type "%s".', $type));
    }

    public static function forProvider(RecordType $type, ProviderId $provider): self
    {
        return new self(sprintf('Record type %s is not supported by provider "%s".', $type->value, $provider->value));
    }
}
