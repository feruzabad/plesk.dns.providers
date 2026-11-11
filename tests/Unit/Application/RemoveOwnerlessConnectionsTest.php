<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Application\RemoveOwnerlessConnections;
use PleskExt\DnsProviders\Domain\BindingCollection;
use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Domain\BindingMode;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ClientHierarchy;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ClientNode;
use PleskExt\DnsProviders\Domain\ClientType;
use PleskExt\DnsProviders\Domain\ConnectionCollection;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ConnectionStatus;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\ProviderZoneId;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;

final class RemoveOwnerlessConnectionsTest extends TestCase
{
    private const ADMIN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const RESELLER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const DELETED = 'cccccccccccccccccccccccccccccccc';
    private const DEMOTED = 'dddddddddddddddddddddddddddddddd';

    /** @var list<string> */
    private array $deletedConnections = [];

    /** @var list<string> */
    private array $forgottenCredentials = [];

    /** @var list<int> */
    private array $deletedBindings = [];

    public function testRemovesOnlyConnectionsWhoseOwnerCanNoLongerOwnThem(): void
    {
        $removed = $this->useCase($this->hierarchy())->run();

        self::assertSame(2, $removed);
        self::assertSame([self::DELETED, self::DEMOTED], $this->deletedConnections);
        self::assertSame([self::DELETED, self::DEMOTED], $this->forgottenCredentials);
    }

    public function testRemovesBindingsOfRemovedConnectionsOnly(): void
    {
        $this->useCase($this->hierarchy())->run();

        self::assertSame([31], $this->deletedBindings);
    }

    public function testDoesNothingWhenTheClientListCannotBeRead(): void
    {
        $removed = $this->useCase(new ClientHierarchy())->run();

        self::assertSame(0, $removed);
        self::assertSame([], $this->deletedConnections);
        self::assertSame([], $this->forgottenCredentials);
        self::assertSame([], $this->deletedBindings);
    }

    private function hierarchy(): ClientHierarchy
    {
        return new ClientHierarchy(
            new ClientNode(ClientId::fromInt(1), ClientType::Admin, null),
            new ClientNode(ClientId::fromInt(2), ClientType::Reseller, ClientId::fromInt(1)),
            // Client 3 was deleted. Client 4 was a reseller and is now a customer.
            new ClientNode(ClientId::fromInt(4), ClientType::Customer, ClientId::fromInt(1)),
        );
    }

    private function useCase(ClientHierarchy $hierarchy): RemoveOwnerlessConnections
    {
        $clients = self::createStub(ClientHierarchyRepository::class);
        $clients->method('load')->willReturn($hierarchy);

        $connections = self::createStub(ConnectionRepository::class);
        $connections->method('listAll')->willReturn(new ConnectionCollection(
            $this->connection(self::ADMIN, 1),
            $this->connection(self::RESELLER, 2),
            $this->connection(self::DELETED, 3),
            $this->connection(self::DEMOTED, 4),
        ));
        $connections->method('delete')->willReturnCallback(function (ConnectionId $id): void {
            $this->deletedConnections[] = $id->value;
        });

        $credentials = self::createStub(CredentialVault::class);
        $credentials->method('forget')->willReturnCallback(function (ConnectionId $id): void {
            $this->forgottenCredentials[] = $id->value;
        });

        $bindings = self::createStub(BindingRepository::class);
        $bindings->method('listByConnection')->willReturnCallback(
            fn (ConnectionId $id): BindingCollection => match ($id->value) {
                self::ADMIN => new BindingCollection($this->binding(11, self::ADMIN)),
                self::DELETED => new BindingCollection($this->binding(31, self::DELETED)),
                default => new BindingCollection(),
            },
        );
        $bindings->method('delete')->willReturnCallback(function (DomainBinding $binding): void {
            $this->deletedBindings[] = $binding->id === null ? 0 : $binding->id->value;
        });

        return new RemoveOwnerlessConnections($clients, $connections, $credentials, $bindings);
    }

    private function connection(string $id, int $owner): ProviderConnection
    {
        return new ProviderConnection(
            ConnectionId::fromString($id),
            ProviderId::fromString('cloudflare'),
            ClientId::fromInt($owner),
            'Connection ' . $owner,
            null,
            ConnectionStatus::Active,
        );
    }

    private function binding(int $id, string $connectionId): DomainBinding
    {
        return new DomainBinding(
            BindingId::fromInt($id),
            DomainId::fromInt($id),
            ConnectionId::fromString($connectionId),
            ProviderZoneId::fromString('zone-' . $id),
            ZoneName::fromString('d' . $id . '.example'),
            BindingMode::Export,
            BindingStatus::Active,
            ClientId::fromInt(1),
            ClientId::fromInt(1),
            true,
            false,
            null,
            null,
        );
    }
}
