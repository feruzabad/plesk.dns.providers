<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Application\ProviderRegistry;
use PleskExt\DnsProviders\Application\UnbindDomain;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Domain\BindingMode;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ClientType;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ConnectionStatus;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\NameserverSet;
use PleskExt\DnsProviders\Domain\ProviderAccountId;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\ProviderZone;
use PleskExt\DnsProviders\Domain\ProviderZoneId;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Domain\ZoneStatus;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\Exception\ProviderUnavailable;
use PleskExt\DnsProviders\Port\ProviderClient;
use PleskExt\DnsProviders\Port\ProviderFactory;

final class UnbindDomainTest extends TestCase
{
    /** @var list<string> */
    private array $events = [];

    public function testKeepsTheProviderZoneByDefault(): void
    {
        self::assertTrue($this->useCase('zone-1')->unbind($this->admin(), DomainId::fromInt(10)));

        self::assertSame(['delete binding'], $this->events);
    }

    public function testDeletesTheBoundZoneBeforeTheBindingWhenAsked(): void
    {
        $this->useCase('zone-1')->unbind($this->admin(), DomainId::fromInt(10), true);

        self::assertSame(['delete zone zone-1', 'delete binding'], $this->events);
    }

    public function testDoesNotDeleteAZoneThatIsNotTheBoundOne(): void
    {
        $useCase = $this->useCase('zone-recreated');

        try {
            $useCase->unbind($this->admin(), DomainId::fromInt(10), true);
            self::fail('A zone with another id must not be deleted.');
        } catch (InvalidArgumentException) {
        }

        self::assertSame([], $this->events, 'The binding is kept so the request can be repeated.');
    }

    public function testUnbindsWhenTheZoneIsAlreadyGone(): void
    {
        $this->useCase(null)->unbind($this->admin(), DomainId::fromInt(10), true);

        self::assertSame(['delete binding'], $this->events);
    }

    public function testKeepsTheBindingWhenTheProviderFails(): void
    {
        $useCase = $this->useCase('zone-1', deleteFails: true);

        try {
            $useCase->unbind($this->admin(), DomainId::fromInt(10), true);
            self::fail('The provider failure must be reported.');
        } catch (ProviderUnavailable) {
        }

        self::assertSame([], $this->events);
    }

    public function testAnotherAccountCannotUnbind(): void
    {
        $reseller = new Actor(ClientId::fromInt(2), ClientType::Reseller, true);

        $this->expectException(InvalidArgumentException::class);

        $this->useCase('zone-1')->unbind($reseller, DomainId::fromInt(10), true);
    }

    private function useCase(?string $zoneIdAtProvider, bool $deleteFails = false): UnbindDomain
    {
        $zoneName = ZoneName::fromString('example.com');
        $connectionId = ConnectionId::fromString('0123456789abcdef0123456789abcdef');
        $binding = new DomainBinding(
            BindingId::fromInt(1),
            DomainId::fromInt(10),
            $connectionId,
            ProviderZoneId::fromString('zone-1'),
            $zoneName,
            BindingMode::Export,
            BindingStatus::Active,
            ClientId::fromInt(1),
            ClientId::fromInt(1),
            true,
            false,
            null,
            null,
        );

        $bindings = self::createStub(BindingRepository::class);
        $bindings->method('findByDomainId')->willReturn($binding);
        $bindings->method('delete')->willReturnCallback(function (): void {
            $this->events[] = 'delete binding';
        });

        $client = self::createStub(ProviderClient::class);
        $client->method('findZone')->willReturn($zoneIdAtProvider === null ? null : new ProviderZone(
            ProviderZoneId::fromString($zoneIdAtProvider),
            $zoneName,
            ProviderAccountId::fromString('account-1'),
            ZoneStatus::Active,
            new NameserverSet(),
        ));
        $client->method('deleteZone')->willReturnCallback(function (ProviderZone $zone) use ($deleteFails): void {
            if ($deleteFails) {
                throw new ProviderUnavailable('The provider is unavailable.', true);
            }

            $this->events[] = 'delete zone ' . $zone->id->value;
        });
        $factory = self::createStub(ProviderFactory::class);
        $factory->method('providerId')->willReturn(ProviderId::fromString('cloudflare'));
        $factory->method('create')->willReturn($client);

        $connections = self::createStub(ConnectionRepository::class);
        $connections->method('find')->willReturn(new ProviderConnection(
            $connectionId,
            ProviderId::fromString('cloudflare'),
            ClientId::fromInt(1),
            'Test',
            ProviderAccountId::fromString('account-1'),
            ConnectionStatus::Active,
        ));
        $credentials = self::createStub(CredentialVault::class);
        $credentials->method('reveal')->willReturn(Secret::fromString('secret'));

        return new UnbindDomain($bindings, new ProviderRegistry($factory), $connections, $credentials);
    }

    private function admin(): Actor
    {
        return new Actor(ClientId::fromInt(1), ClientType::Admin, true);
    }
}
