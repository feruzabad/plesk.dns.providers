<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use PleskExt\DnsProviders\Domain\Exception\UnsupportedRecordType;

enum RecordType: string
{
    case A = 'A';
    case AAAA = 'AAAA';
    case CNAME = 'CNAME';
    case MX = 'MX';
    case NS = 'NS';
    case PTR = 'PTR';
    case TXT = 'TXT';
    case SRV = 'SRV';
    case CAA = 'CAA';
    case DS = 'DS';
    case TLSA = 'TLSA';
    case HTTPS = 'HTTPS';

    public static function fromPlesk(string $type): self
    {
        return self::tryFrom(strtoupper($type)) ?? throw UnsupportedRecordType::forPlesk($type);
    }

    public static function fromCloudflare(string $type): self
    {
        return self::tryFrom(strtoupper($type)) ?? throw UnsupportedRecordType::forCloudflare($type);
    }

    public function isProxyable(): bool
    {
        return match ($this) {
            self::A, self::AAAA, self::CNAME => true,
            default => false,
        };
    }
}
