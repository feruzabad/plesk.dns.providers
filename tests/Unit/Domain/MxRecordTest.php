<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Domain;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\DomainName;
use PleskExt\DnsProviders\Domain\MxRecord;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\Ttl;

final class MxRecordTest extends TestCase
{
    public function testAcceptsANullMx(): void
    {
        // RFC 7505: a domain that accepts no mail publishes "MX 0 .".
        $record = new MxRecord(RecordName::fromString('example.com'), Ttl::auto(), 0, DomainName::fromString('.'));

        self::assertTrue($record->exchange->isRoot());
    }

    public function testRejectsTheRootWithAnotherPriority(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MxRecord(RecordName::fromString('example.com'), Ttl::auto(), 10, DomainName::fromString('.'));
    }
}
