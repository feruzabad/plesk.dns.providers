<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Provider\Cloudflare;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Provider\Cloudflare\CloudflareCapabilities;

final class CloudflareCapabilitiesTest extends TestCase
{
    public function testAcceptsATxtValueOf4096WireBytes(): void
    {
        // 4080 characters are 16 strings: 4080 + 16 length bytes = 4096.
        CloudflareCapabilities::create()->validateRecord($this->txt(4080));

        $this->addToAssertionCount(1);
    }

    public function testRejectsATxtValueLongerThan4096WireBytes(): void
    {
        // Cloudflare: "Record content exceeds the allowed length of 4096 wire format bytes."
        $this->expectException(InvalidArgumentException::class);

        CloudflareCapabilities::create()->validateRecord($this->txt(4081));
    }

    private function txt(int $length): TxtRecord
    {
        return new TxtRecord(RecordName::fromString('_long.example.com'), Ttl::auto(), str_repeat('a', $length));
    }
}
