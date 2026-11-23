<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Application\ConfigureBinding;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Domain\BindingMode;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ClientType;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\ProviderZoneId;
use PleskExt\DnsProviders\Domain\ProxyHost;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\BindingRepository;

final class ConfigureBindingTest extends TestCase
{
    private const ADMIN = 1;
    private const RESELLER = 2;

    private InMemoryRecordProxy $recordProxy;
    private InMemoryPanelZone $panel;
    private DomainBinding $binding;

    protected function setUp(): void
    {
        $this->recordProxy = new InMemoryRecordProxy();
        $this->panel = new InMemoryPanelZone(
            RecordFactory::a('example.com', '192.0.2.10'),
            RecordFactory::a('www.example.com', '192.0.2.10'),
            RecordFactory::a('mail.example.com', '192.0.2.11'),
            RecordFactory::mx('example.com', 10, 'mail.example.com'),
        );
        $this->panel->serviceHosts = ['mail.example.com'];
        $this->binding = $this->binding(false);
    }

    public function testListsTheProxyableHostsWithTheirState(): void
    {
        $this->binding = $this->binding(true);
        $this->recordProxy->stored[7] = ['www.example.com' => false];

        $hosts = $this->configure()->proxyHosts($this->actor(self::ADMIN), DomainId::fromInt(10));

        self::assertSame(
            ['example.com proxied', 'mail.example.com plain protected', 'www.example.com plain'],
            array_map(static fn (ProxyHost $host): string => trim(sprintf(
                '%s %s %s',
                $host->name->value,
                $host->proxied ? 'proxied' : 'plain',
                $host->protected ? 'protected' : '',
            )), $hosts),
        );
    }

    public function testStoresAnExplicitChoiceForEveryHostOfTheZone(): void
    {
        $saved = $this->configure()->setProxy(
            $this->actor(self::ADMIN),
            DomainId::fromInt(10),
            true,
            ['www.example.com' => true, 'gone.example.com' => true],
        );

        self::assertTrue($saved->proxyWebRecords);
        self::assertSame(
            ['example.com' => false, 'mail.example.com' => false, 'www.example.com' => true],
            $this->recordProxy->stored[7],
            'Hosts keep their state when only the default changes; unknown names are ignored.',
        );
    }

    public function testAnotherAccountCannotConfigureTheBinding(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->configure()->setProxy($this->actor(self::RESELLER), DomainId::fromInt(10), true, []);
    }

    private function configure(): ConfigureBinding
    {
        $bindings = self::createStub(BindingRepository::class);
        $bindings->method('findByDomainId')->willReturnCallback(fn (): DomainBinding => $this->binding);
        $bindings->method('save')->willReturnArgument(0);

        return new ConfigureBinding($bindings, $this->panel, $this->recordProxy);
    }

    private function binding(bool $proxyByDefault): DomainBinding
    {
        return new DomainBinding(
            BindingId::fromInt(7),
            DomainId::fromInt(10),
            ConnectionId::fromString('0123456789abcdef0123456789abcdef'),
            ProviderZoneId::fromString('zone-1'),
            ZoneName::fromString('example.com'),
            BindingMode::Export,
            BindingStatus::Active,
            ClientId::fromInt(self::ADMIN),
            ClientId::fromInt(self::ADMIN),
            true,
            $proxyByDefault,
            null,
            null,
        );
    }

    private function actor(int $clientId): Actor
    {
        return new Actor(
            ClientId::fromInt($clientId),
            $clientId === self::ADMIN ? ClientType::Admin : ClientType::Reseller,
            true,
        );
    }
}
