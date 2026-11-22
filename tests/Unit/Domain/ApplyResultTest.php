<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Domain;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\ApplyResult;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\IpAddress;
use PleskExt\DnsProviders\Domain\RecordFailure;
use PleskExt\DnsProviders\Domain\RecordFailureCollection;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\UnsupportedRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;

final class ApplyResultTest extends TestCase
{
    public function testAnUnreadablePanelRecordIsAFailure(): void
    {
        $result = ApplyResult::empty()->withUnreadable(new UnsupportedRecordCollection(
            new UnsupportedRecord(RecordName::fromString('_long.example.com'), 'TXT', 'Too long.'),
        ));

        self::assertTrue($result->hasFailures());
        self::assertSame(1, $result->failureCount());
    }

    public function testCountsProviderFailuresAndUnreadableRecordsTogether(): void
    {
        $failure = new RecordFailure(
            new ARecord(RecordName::fromString('www.example.com'), Ttl::seconds(30), IpAddress::fromString('192.0.2.1')),
            'TTL 30 is outside the allowed range 60..86400.',
            false,
        );
        $result = (new ApplyResult(1, 2, 3, 4, new RecordFailureCollection($failure)))->withUnreadable(new UnsupportedRecordCollection(
            new UnsupportedRecord(RecordName::fromString('_long.example.com'), 'TXT', 'Too long.'),
        ));

        self::assertSame(2, $result->failureCount());
        self::assertSame([1, 2, 3, 4], [$result->created, $result->updated, $result->deleted, $result->unchanged]);
    }
}
