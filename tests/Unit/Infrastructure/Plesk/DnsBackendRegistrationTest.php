<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Infrastructure\Plesk;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Infrastructure\Plesk\DnsBackendRegistration;

final class DnsBackendRegistrationTest extends TestCase
{
    public function testTheBackendCommandRunsTheExtensionScript(): void
    {
        self::assertSame(
            '/usr/local/psa/bin/extension --exec dns-providers dns-backend.php',
            DnsBackendRegistration::commandFor('dns-providers'),
        );
    }
}
