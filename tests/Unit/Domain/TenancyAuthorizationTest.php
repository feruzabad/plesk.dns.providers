<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Domain;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\BindingAuthorization;
use PleskExt\DnsProviders\Domain\ClientHierarchy;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ClientNode;
use PleskExt\DnsProviders\Domain\ClientType;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ConnectionStatus;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;

final class TenancyAuthorizationTest extends TestCase
{
    private ClientHierarchy $hierarchy;
    private BindingAuthorization $authorization;

    protected function setUp(): void
    {
        $this->hierarchy = new ClientHierarchy(
            new ClientNode(ClientId::fromInt(1), ClientType::Admin, null),
            new ClientNode(ClientId::fromInt(2), ClientType::Reseller, ClientId::fromInt(1)),
            new ClientNode(ClientId::fromInt(3), ClientType::Customer, ClientId::fromInt(1)),
            new ClientNode(ClientId::fromInt(4), ClientType::Customer, ClientId::fromInt(2)),
            new ClientNode(ClientId::fromInt(5), ClientType::Reseller, ClientId::fromInt(1)),
        );
        $this->authorization = new BindingAuthorization();
    }

    public function testHostingProviderIsOwnerForAdminAndReseller(): void
    {
        self::assertSame(1, $this->hierarchy->hostingProvider(ClientId::fromInt(1))->value);
        self::assertSame(2, $this->hierarchy->hostingProvider(ClientId::fromInt(2))->value);
    }

    public function testHostingProviderIsNearestResellerForCustomer(): void
    {
        self::assertSame(2, $this->hierarchy->hostingProvider(ClientId::fromInt(4))->value);
    }

    public function testHostingProviderIsAdminForDirectAdminCustomer(): void
    {
        self::assertSame(1, $this->hierarchy->hostingProvider(ClientId::fromInt(3))->value);
    }

    public function testResellerCanBindOwnConnectionToCustomerDomain(): void
    {
        self::assertTrue($this->authorization->canBind(
            $this->resellerActor(2),
            $this->connection(2),
            ClientId::fromInt(4),
            $this->hierarchy,
        ));
    }

    public function testAdminCanBindOwnConnectionToDirectCustomerDomain(): void
    {
        self::assertTrue($this->authorization->canBind(
            $this->adminActor(),
            $this->connection(1),
            ClientId::fromInt(3),
            $this->hierarchy,
        ));
    }

    public function testAdminCannotTakeOverResellerHostedCustomer(): void
    {
        self::assertFalse($this->authorization->canBind(
            $this->adminActor(),
            $this->connection(1),
            ClientId::fromInt(4),
            $this->hierarchy,
        ));
    }

    public function testResellerCannotBindToAnotherResellersCustomer(): void
    {
        self::assertFalse($this->authorization->canBind(
            $this->resellerActor(5),
            $this->connection(5),
            ClientId::fromInt(4),
            $this->hierarchy,
        ));
    }

    public function testCustomerNeverAccessesTheExtension(): void
    {
        $customer = new Actor(ClientId::fromInt(4), ClientType::Customer, true);

        self::assertFalse($customer->canAccessExtension());
        self::assertFalse($this->authorization->canBind(
            $customer,
            $this->connection(2),
            ClientId::fromInt(4),
            $this->hierarchy,
        ));
    }

    public function testResellerWithoutManageDnsCannotAccess(): void
    {
        $reseller = new Actor(ClientId::fromInt(2), ClientType::Reseller, false);

        self::assertFalse($reseller->canAccessExtension());
    }

    public function testBindingBecomesInvalidWhenHostingProviderChanges(): void
    {
        $connection = $this->connection(2);
        $owner = ClientId::fromInt(4);

        self::assertTrue($this->authorization->isValidBinding($connection, $owner, $this->hierarchy));

        $moved = new ClientHierarchy(
            new ClientNode(ClientId::fromInt(1), ClientType::Admin, null),
            new ClientNode(ClientId::fromInt(2), ClientType::Reseller, ClientId::fromInt(1)),
            new ClientNode(ClientId::fromInt(3), ClientType::Customer, ClientId::fromInt(1)),
            new ClientNode(ClientId::fromInt(4), ClientType::Customer, ClientId::fromInt(5)),
            new ClientNode(ClientId::fromInt(5), ClientType::Reseller, ClientId::fromInt(1)),
        );

        self::assertFalse($this->authorization->isValidBinding($connection, $owner, $moved));
    }

    public function testUnknownClientIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->hierarchy->node(ClientId::fromInt(99));
    }

    private function adminActor(): Actor
    {
        return new Actor(ClientId::fromInt(1), ClientType::Admin, true);
    }

    private function resellerActor(int $clientId): Actor
    {
        return new Actor(ClientId::fromInt($clientId), ClientType::Reseller, true);
    }

    private function connection(int $ownerClientId): ProviderConnection
    {
        return new ProviderConnection(
            ConnectionId::fromString('connection-' . $ownerClientId),
            ProviderId::fromString('cloudflare'),
            ClientId::fromInt($ownerClientId),
            'Test connection',
            null,
            ConnectionStatus::Active,
        );
    }
}
