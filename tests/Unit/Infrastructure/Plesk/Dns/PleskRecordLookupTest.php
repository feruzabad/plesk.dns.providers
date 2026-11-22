<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Infrastructure\Plesk\Dns;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\TlsaRecord;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskRecordLookup;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskRecordPayload;

final class PleskRecordLookupTest extends TestCase
{
    public function testFindsATlsaRecordWhoseDataPleskStoresInLowerCase(): void
    {
        // `plesk bin dns --del` does not find this record with upper-case data.
        $candidates = [
            5 => $this->row('_443._tcp.example.com.', 'TLSA', str_repeat('ab', 32), '3 1 1'),
            6 => $this->row('www.example.com.', 'A', '192.0.2.10'),
        ];

        self::assertSame(5, PleskRecordLookup::find($this->tlsa(str_repeat('AB', 32)), $candidates));
    }

    public function testFindsATxtValueEndingWithADash(): void
    {
        $candidates = [
            7 => $this->row('_domainkey.example.com.', 'TXT', 'o=-'),
            8 => $this->row('_domainkey.example.com.', 'TXT', 'o=~'),
        ];
        $record = new TxtRecord(RecordName::fromString('_domainkey.example.com'), Ttl::auto(), 'o=-');

        self::assertSame(7, PleskRecordLookup::find($record, $candidates));
    }

    public function testDoesNotGuessBetweenTwoMatchingRecords(): void
    {
        $candidates = [
            5 => $this->row('_443._tcp.example.com.', 'TLSA', str_repeat('ab', 32), '3 1 1'),
            9 => $this->row('_443._tcp.example.com.', 'TLSA', str_repeat('AB', 32), '3 1 1'),
        ];

        self::assertNull(PleskRecordLookup::find($this->tlsa(str_repeat('AB', 32)), $candidates));
    }

    public function testFindsNothingWhenNoRecordMatches(): void
    {
        $candidates = [
            5 => $this->row('_443._tcp.example.com.', 'TLSA', str_repeat('cd', 32), '3 1 1'),
            6 => $this->row('example.com.', 'MX', 'mail.example.com.', 'not-a-number'),
        ];

        self::assertNull(PleskRecordLookup::find($this->tlsa(str_repeat('AB', 32)), $candidates));
    }

    private function tlsa(string $certificate): TlsaRecord
    {
        return new TlsaRecord(RecordName::fromString('_443._tcp.example.com'), Ttl::auto(), 3, 1, 1, $certificate);
    }

    private function row(string $host, string $type, string $value, string $opt = ''): PleskRecordPayload
    {
        return new PleskRecordPayload($host, $host, $type, $value, $opt, $value, null);
    }
}
