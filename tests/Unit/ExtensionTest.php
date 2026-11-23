<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Extension;

final class ExtensionTest extends TestCase
{
    public function testIdentifierIsSlugLike(): void
    {
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9-]+$/', Extension::ID);
    }

    public function testFormKeySurvivesZendFieldNaming(): void
    {
        self::assertMatchesRegularExpression('/^[a-zA-Z][a-zA-Z0-9]*$/', Extension::FORM_KEY);
    }

    public function testVersionIsSemantic(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', Extension::VERSION);
    }
}
