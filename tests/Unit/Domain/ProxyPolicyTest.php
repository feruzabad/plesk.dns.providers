<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Domain;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\RecordName;

final class ProxyPolicyTest extends TestCase
{
    public function testNothingIsProxiedByDefault(): void
    {
        self::assertFalse((new ProxyPolicy())->isProxied($this->host('www.example.com')));
    }

    public function testAHostWithoutAChoiceFollowsTheDefault(): void
    {
        self::assertTrue((new ProxyPolicy(true))->isProxied($this->host('www.example.com')));
    }

    public function testAnExplicitChoiceWinsOverTheDefault(): void
    {
        $policy = new ProxyPolicy(true, ['www.example.com' => false, 'Shop.Example.com.' => true]);

        self::assertFalse($policy->isProxied($this->host('www.example.com')));
        self::assertTrue($policy->isProxied($this->host('shop.example.com')));
        self::assertTrue((new ProxyPolicy(false, ['www.example.com' => true]))->isProxied($this->host('www.example.com')));
    }

    public function testAHostThatMailOrNameServiceDependsOnIsNotProxiedByDefault(): void
    {
        $policy = (new ProxyPolicy(true))->protecting('mail.example.com.', 'ns1.example.com');

        self::assertFalse($policy->isProxied($this->host('mail.example.com')));
        self::assertFalse($policy->isProxied($this->host('ns1.example.com')));
        self::assertTrue($policy->isProtected($this->host('mail.example.com')));
        self::assertTrue($policy->isProxied($this->host('www.example.com')));
    }

    public function testAnExplicitChoiceAlsoWinsForAProtectedHost(): void
    {
        $policy = (new ProxyPolicy(false, ['mail.example.com' => true]))->protecting('mail.example.com');

        self::assertTrue($policy->isProxied($this->host('mail.example.com')));
    }

    private function host(string $name): RecordName
    {
        return RecordName::fromString($name);
    }
}
