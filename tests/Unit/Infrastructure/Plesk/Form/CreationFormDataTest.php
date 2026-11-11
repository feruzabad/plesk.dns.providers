<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Infrastructure\Plesk\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Infrastructure\Plesk\Form\CreationFormData;

final class CreationFormDataTest extends TestCase
{
    public function testReadsAddDomainFormAsObservedOnPlesk(): void
    {
        $data = [
            'applicationName' => '',
            'domainName' => ['name' => 'HookTest.2951453.xyz', 'assignToCustomer' => '0', 'webspace' => '1'],
            'dnsproviders' => ['dns_providers_connection_id' => 'abc'],
        ];

        self::assertSame('hooktest.2951453.xyz', CreationFormData::zoneName($data)?->value);
    }

    public function testReadsAddSubscriptionForm(): void
    {
        $prefixed = ['subscription' => ['domainInfo' => ['domainName' => 'example.org.']]];
        $bare = ['domainInfo' => ['domainName' => 'example.org']];

        self::assertSame('example.org', CreationFormData::zoneName($prefixed)?->value);
        self::assertSame('example.org', CreationFormData::zoneName($bare)?->value);
    }

    public function testConvertsInternationalizedNamesToPunycode(): void
    {
        if (!function_exists('idn_to_ascii')) {
            self::markTestSkipped('ext-intl is not available.');
        }

        self::assertSame(
            'xn--mnchen-3ya.example',
            CreationFormData::zoneName(['domainName' => ['name' => 'München.example']])?->value,
        );
    }

    #[DataProvider('unusableData')]
    public function testReturnsNullWhenNoUsableNameIsPresent(mixed $data): void
    {
        self::assertNull(CreationFormData::zoneName($data));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableData(): iterable
    {
        yield 'not an array' => [null];
        yield 'missing field' => [['dnsproviders' => []]];
        yield 'empty name' => [['domainName' => ['name' => '  ']]];
        yield 'non-string name' => [['domainName' => ['name' => ['x']]]];
        yield 'invalid name' => [['domainName' => ['name' => 'not a domain']]];
        yield 'single label' => [['domainName' => ['name' => 'localhost']]];
    }
}
