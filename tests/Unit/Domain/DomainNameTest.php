<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Domain;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\DomainName;

final class DomainNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function targets(): iterable
    {
        yield 'Microsoft 365 DKIM' => ['selector1-example-com._domainkey.example.onmicrosoft.com'];
        yield 'ACM validation' => ['_3639ac514e785e898d2646601fa951d5.mhbtsbpdnt.acm-validations.aws'];
        yield 'plain host' => ['mail.example.com'];
    }

    #[DataProvider('targets')]
    public function testAcceptsRecordTargets(string $target): void
    {
        self::assertSame($target, DomainName::fromString($target . '.')->value);
    }

    public function testRejectsInvalidCharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DomainName::fromString('bad name.example.com');
    }
}
