<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\DomainName;
use PleskExt\DnsProviders\Domain\DsRecord;
use PleskExt\DnsProviders\Domain\IpAddress;
use PleskExt\DnsProviders\Domain\MxRecord;
use PleskExt\DnsProviders\Domain\NsRecord;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordOptions;
use PleskExt\DnsProviders\Domain\Ttl;

final class RecordFactory
{
    public static function a(string $name, string $ip, ?int $ttl = null, bool $proxied = false): ARecord
    {
        return new ARecord(
            RecordName::fromString($name),
            $ttl === null ? Ttl::auto() : Ttl::seconds($ttl),
            IpAddress::fromString($ip),
            RecordOptions::fromArray(['proxied' => $proxied]),
        );
    }

    public static function mx(string $name, int $priority, string $exchange): MxRecord
    {
        return new MxRecord(RecordName::fromString($name), Ttl::auto(), $priority, DomainName::fromString($exchange));
    }

    public static function ns(string $name, string $nameserver): NsRecord
    {
        return new NsRecord(RecordName::fromString($name), Ttl::auto(), DomainName::fromString($nameserver));
    }

    public static function ds(string $name): DsRecord
    {
        return new DsRecord(RecordName::fromString($name), Ttl::auto(), 12345, 13, 2, str_repeat('0F', 32));
    }

    /**
     * The panel applies one proxy setting to every proxyable record.
     */
    public static function withProxy(Record $record, bool $proxied): Record
    {
        if (!$record instanceof ARecord) {
            return $record;
        }

        return new ARecord(
            $record->name,
            $record->ttl,
            $record->address,
            RecordOptions::fromArray(['proxied' => $proxied]),
        );
    }
}
