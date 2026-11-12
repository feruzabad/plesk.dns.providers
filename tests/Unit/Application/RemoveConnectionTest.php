<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Application\RemoveConnection;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ClientType;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ConnectionStatus;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;

final class RemoveConnectionTest extends TestCase
{
    /** @var list<string> */
    private array $events = [];
    private InMemoryPendingBindings $pending;

    protected function setUp(): void
    {
        $this->pending = new InMemoryPendingBindings();
    }

    public function testRemovesAnUnusedConnectionWithItsCredentialsAndOpenChoices(): void
    {
        $this->pending->add(ClientId::fromInt(1), $this->connectionId(), ZoneName::fromString('new.example'));

        $this->useCase(owner: 1, bindings: 0)->remove($this->actor(1), $this->connectionId());

        self::assertSame(['forget credentials', 'delete connection'], $this->events);
        self::assertSame(0, $this->pending->openCount());
    }

    public function testRefusesAConnectionThatStillHasBindings(): void
    {
        $useCase = $this->useCase(owner: 1, bindings: 2);

        self::assertSame(2, $useCase->blockingBindings($this->actor(1), $this->connectionId()));

        try {
            $useCase->remove($this->actor(1), $this->connectionId());
            self::fail('A connection in use must not be removed.');
        } catch (InvalidArgumentException $exception) {
            self::assertInstanceOf(UserError::class, $exception);
            self::assertSame('errorConnectionInUse', $exception->messageKey);
            self::assertSame(['count' => 2], $exception->parameters);
        }

        self::assertSame([], $this->events);
    }

    public function testAnotherAccountsConnectionLooksMissing(): void
    {
        $useCase = $this->useCase(owner: 2, bindings: 0);

        try {
            $useCase->remove($this->actor(1), $this->connectionId());
            self::fail('The administrator must not remove a reseller connection.');
        } catch (InvalidArgumentException $exception) {
            self::assertInstanceOf(UserError::class, $exception);
            self::assertSame('errorConnectionNotFound', $exception->messageKey);
        }

        self::assertSame([], $this->events);
    }

    public function testCustomersCannotRemoveConnections(): void
    {
        $customer = new Actor(ClientId::fromInt(4), ClientType::Customer, true);

        $this->expectException(InvalidArgumentException::class);

        $this->useCase(owner: 4, bindings: 0)->remove($customer, $this->connectionId());
    }

    private function useCase(int $owner, int $bindings): RemoveConnection
    {
        $connections = self::createStub(ConnectionRepository::class);
        $connections->method('find')->willReturn(new ProviderConnection(
            $this->connectionId(),
            ProviderId::fromString('cloudflare'),
            ClientId::fromInt($owner),
            'Test',
            null,
            ConnectionStatus::Active,
        ));
        $connections->method('delete')->willReturnCallback(function (): void {
            $this->events[] = 'delete connection';
        });
        $credentials = self::createStub(CredentialVault::class);
        $credentials->method('forget')->willReturnCallback(function (): void {
            $this->events[] = 'forget credentials';
        });
        $bindingRepository = self::createStub(BindingRepository::class);
        $bindingRepository->method('countByConnection')->willReturn($bindings);

        return new RemoveConnection($connections, $credentials, $bindingRepository, $this->pending);
    }

    private function actor(int $id): Actor
    {
        return new Actor(ClientId::fromInt($id), $id === 1 ? ClientType::Admin : ClientType::Reseller, true);
    }

    private function connectionId(): ConnectionId
    {
        return ConnectionId::fromString('0123456789abcdef0123456789abcdef');
    }
}
