<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Application\BindDomain;
use PleskExt\DnsProviders\Application\CaptureZone;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Application\ProviderRegistry;
use PleskExt\DnsProviders\Application\SyncBinding;
use PleskExt\DnsProviders\Domain\BindingAuthorization;
use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Domain\BindingMode;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ClientHierarchy;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ClientNode;
use PleskExt\DnsProviders\Domain\ClientType;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ConnectionStatus;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\NameserverSet;
use PleskExt\DnsProviders\Domain\PleskDomain;
use PleskExt\DnsProviders\Domain\ProviderAccountId;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\ProviderZone;
use PleskExt\DnsProviders\Domain\ProviderZoneId;
use PleskExt\DnsProviders\Domain\RecordFailureCollection;
use PleskExt\DnsProviders\Domain\RecordPlan;
use PleskExt\DnsProviders\Domain\RecordUpdate;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Domain\ZoneStatus;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use PleskExt\DnsProviders\Port\DomainRepository;
use PleskExt\DnsProviders\Port\Exception\ProviderValidationFailed;
use PleskExt\DnsProviders\Port\ProviderClient;
use PleskExt\DnsProviders\Port\ProviderFactory;
use PleskExt\DnsProviders\Port\SyncRunRepository;
use PleskExt\DnsProviders\Port\ZoneLock;

final class CaptureZoneTest extends TestCase
{
    private const ADMIN = 1;
    private const RESELLER = 2;
    private const CUSTOMER_OF_RESELLER = 4;

    private InMemoryPendingBindings $pending;
    private ZoneName $zone;

    protected function setUp(): void
    {
        $this->pending = new InMemoryPendingBindings();
        $this->zone = ZoneName::fromString('new.example');
    }

    public function testFailedBindIsRecordedAndNotRetried(): void
    {
        $this->pending->add(ClientId::fromInt(self::ADMIN), $this->connectionId(), $this->zone);
        $client = self::createStub(ProviderClient::class);
        $client->method('findZone')->willReturn(null);
        $client->method('createZone')->willThrowException(new ProviderValidationFailed('[1116] root domain required'));
        $capture = $this->captureZone(self::ADMIN, self::ADMIN, $client);

        try {
            $capture->capture($this->zone);
            self::fail('The bind failure must reach the backend so it is logged.');
        } catch (ProviderValidationFailed) {
        }

        $failed = $this->pending->listFailed(ClientId::fromInt(self::ADMIN));
        self::assertCount(1, $failed);
        self::assertSame('new.example', $failed[0]->zoneName->value);
        self::assertSame('[1116] root domain required', $failed[0]->error);

        // The update that follows the create must not try again.
        $capture->capture($this->zone);
        self::assertCount(1, $this->pending->listFailed(ClientId::fromInt(self::ADMIN)));
    }

    public function testChoiceForAnotherDomainIsNotUsed(): void
    {
        $this->pending->add(ClientId::fromInt(self::ADMIN), $this->connectionId(), ZoneName::fromString('other.example'));
        $client = self::createMock(ProviderClient::class);
        $client->expects(self::never())->method('findZone');
        $client->expects(self::never())->method('createZone');

        $this->captureZone(self::ADMIN, self::ADMIN, $client)->capture($this->zone);

        self::assertSame(1, $this->pending->openCount());
    }

    public function testChoiceOfAnotherHostingProviderIsNotUsed(): void
    {
        // The administrator chose a provider, but the domain went to a
        // reseller's customer: the reseller is the hosting provider.
        $this->pending->add(ClientId::fromInt(self::ADMIN), $this->connectionId(), $this->zone);
        $client = self::createMock(ProviderClient::class);
        $client->expects(self::never())->method('findZone');

        $this->captureZone(self::CUSTOMER_OF_RESELLER, self::ADMIN, $client)->capture($this->zone);

        self::assertSame(1, $this->pending->openCount());
        self::assertSame([], $this->pending->listFailed(ClientId::fromInt(self::RESELLER)));
    }

    public function testSuccessfulBindClearsTheChoice(): void
    {
        $this->pending->add(ClientId::fromInt(self::ADMIN), $this->connectionId(), $this->zone);
        $client = self::createStub(ProviderClient::class);
        $client->method('findZone')->willReturn(new ProviderZone(
            ProviderZoneId::fromString('zone-1'),
            $this->zone,
            ProviderAccountId::fromString('account-1'),
            ZoneStatus::Pending,
            new NameserverSet(),
        ));
        $client->method('planRecords')->willReturn(RecordPlan::empty());
        $bindings = self::createMock(BindingRepository::class);
        $bindings->method('findByZoneName')->willReturn(null);
        $bindings->method('findByDomainId')->willReturn(null);
        $bindings->expects(self::once())->method('save')->willReturnArgument(0);

        $this->captureZone(self::ADMIN, self::ADMIN, $client, $bindings)->capture($this->zone);

        self::assertSame(0, $this->pending->openCount());
        self::assertSame([], $this->pending->listFailed(ClientId::fromInt(self::ADMIN)));
    }

    public function testAChoiceDoesNotReplaceTheRecordsOfAnExistingProviderZone(): void
    {
        // Nobody can confirm the replacement while Plesk creates the domain.
        $this->pending->add(ClientId::fromInt(self::ADMIN), $this->connectionId(), $this->zone);
        $client = self::createStub(ProviderClient::class);
        $client->method('findZone')->willReturn(new ProviderZone(
            ProviderZoneId::fromString('zone-1'),
            $this->zone,
            ProviderAccountId::fromString('account-1'),
            ZoneStatus::Active,
            new NameserverSet(),
        ));
        // The first synchronization would change the provider's record.
        $client->method('planRecords')->willReturn(new RecordPlan(
            [],
            [new RecordUpdate(RecordFactory::a('www.example.com', '192.0.2.1'), RecordFactory::a('www.example.com', '192.0.2.2'))],
            [],
            0,
            new RecordFailureCollection(),
        ));

        try {
            $this->captureZone(self::ADMIN, self::ADMIN, $client)->capture($this->zone);
            self::fail('The refusal must reach the backend so it is logged.');
        } catch (UserError $error) {
            self::assertSame('errorProviderZoneHasRecords', $error->messageKey);
        }

        $failed = $this->pending->listFailed(ClientId::fromInt(self::ADMIN));
        self::assertCount(1, $failed);
        self::assertSame(UserError::STORED_PREFIX . 'noteProviderZoneHasRecords', $failed[0]->error);
    }

    public function testAPausedCaptureLeavesTheBindingWaitingAndSendsNothing(): void
    {
        $client = self::createMock(ProviderClient::class);
        $client->expects(self::never())->method('findZone');
        $client->expects(self::never())->method('applyRecords');
        $bindings = self::createMock(BindingRepository::class);
        $bindings->method('findByZoneName')->willReturn($this->binding(BindingStatus::Active));
        $bindings->expects(self::never())->method('save');
        $bindings->expects(self::once())->method('saveStatus')->with(self::callback(
            static fn (DomainBinding $binding): bool => $binding->status === BindingStatus::Pending
                && $binding->lastError === 'i18n:noteSyncPaused',
        ));

        $this->captureZone(self::ADMIN, self::ADMIN, $client, $bindings)->capturePaused($this->zone);
    }

    public function testAPausedCaptureDoesNotReviveAnOrphanedBindingOrApplyAChoice(): void
    {
        $this->pending->add(ClientId::fromInt(self::ADMIN), $this->connectionId(), $this->zone);
        $client = self::createMock(ProviderClient::class);
        $client->expects(self::never())->method('findZone');
        $client->expects(self::never())->method('createZone');
        $bindings = self::createMock(BindingRepository::class);
        $bindings->method('findByZoneName')->willReturnOnConsecutiveCalls($this->binding(BindingStatus::Orphaned), null);
        $bindings->expects(self::never())->method('save');
        $bindings->expects(self::never())->method('saveStatus');
        $capture = $this->captureZone(self::ADMIN, self::ADMIN, $client, $bindings);

        $capture->capturePaused($this->zone);
        $capture->capturePaused($this->zone);

        self::assertSame(1, $this->pending->openCount());
    }

    public function testDeletedDomainDropsItsChoiceAndFailure(): void
    {
        $this->pending->add(ClientId::fromInt(self::ADMIN), $this->connectionId(), $this->zone);
        $pending = $this->pending->consume(ClientId::fromInt(self::ADMIN), $this->zone, new DateTimeImmutable('-1 minute'));
        self::assertNotNull($pending);
        $this->pending->markFailed($pending, 'boom');

        $this->captureZone(self::ADMIN, self::ADMIN, self::createStub(ProviderClient::class), domainExists: false)
            ->captureDeleted($this->zone);

        self::assertSame([], $this->pending->listFailed(ClientId::fromInt(self::ADMIN)));
    }

    public function testADeletionForADomainThatStillExistsKeepsTheBinding(): void
    {
        $bindings = self::createMock(BindingRepository::class);
        $bindings->method('findByZoneName')->willReturn($this->binding(BindingStatus::Active));
        $bindings->expects(self::never())->method('delete');

        $this->captureZone(self::ADMIN, self::ADMIN, self::createStub(ProviderClient::class), $bindings)
            ->captureDeleted($this->zone);
    }

    public function testADeletionForARemovedDomainRemovesTheBinding(): void
    {
        $bindings = self::createMock(BindingRepository::class);
        $bindings->method('findByZoneName')->willReturn($this->binding(BindingStatus::Active));
        $bindings->expects(self::once())->method('delete');

        $renamedTo = $this->captureZone(self::ADMIN, self::ADMIN, self::createStub(ProviderClient::class), $bindings, domainExists: false)
            ->captureDeleted($this->zone);

        self::assertNull($renamedTo);
    }

    public function testARenameEndsTheBindingAndNamesTheNewDomain(): void
    {
        // Plesk deletes the zone of the old name and sends the new one. The
        // provider zone belongs to the old name and stays.
        $bindings = self::createMock(BindingRepository::class);
        $bindings->method('findByZoneName')->willReturn($this->binding(BindingStatus::Active));
        $bindings->expects(self::once())->method('delete');

        $renamedTo = $this->captureZone(
            self::ADMIN,
            self::ADMIN,
            self::createStub(ProviderClient::class),
            $bindings,
            renamedTo: 'renamed.example',
        )->captureDeleted($this->zone);

        self::assertSame('renamed.example', $renamedTo?->value);
    }

    private function captureZone(
        int $domainOwner,
        int $connectionOwner,
        ProviderClient $client,
        ?BindingRepository $bindings = null,
        bool $domainExists = true,
        ?string $renamedTo = null,
    ): CaptureZone {
        $hierarchy = new ClientHierarchy(
            new ClientNode(ClientId::fromInt(self::ADMIN), ClientType::Admin, null),
            new ClientNode(ClientId::fromInt(self::RESELLER), ClientType::Reseller, ClientId::fromInt(self::ADMIN)),
            new ClientNode(ClientId::fromInt(self::CUSTOMER_OF_RESELLER), ClientType::Customer, ClientId::fromInt(self::RESELLER)),
        );
        $domain = new PleskDomain(
            DomainId::fromInt(10),
            $this->zone,
            ClientId::fromInt($domainOwner),
            $hierarchy->hostingProvider(ClientId::fromInt($domainOwner)),
            true,
        );
        $connection = new ProviderConnection(
            $this->connectionId(),
            ProviderId::fromString('cloudflare'),
            ClientId::fromInt($connectionOwner),
            'Test',
            ProviderAccountId::fromString('account-1'),
            ConnectionStatus::Active,
        );

        $current = $renamedTo === null ? $domain : new PleskDomain(
            $domain->id,
            ZoneName::fromString($renamedTo),
            $domain->ownerClientId,
            $domain->hostingProviderClientId,
            true,
        );
        $domains = self::createStub(DomainRepository::class);
        $domains->method('find')->willReturn($domainExists || $renamedTo !== null ? $current : null);
        $domains->method('findByZoneName')->willReturn($domainExists && $renamedTo === null ? $domain : null);
        $clients = self::createStub(ClientHierarchyRepository::class);
        $clients->method('load')->willReturn($hierarchy);
        $connections = self::createStub(ConnectionRepository::class);
        $connections->method('find')->willReturn($connection);
        $credentials = self::createStub(CredentialVault::class);
        $credentials->method('reveal')->willReturn(Secret::fromString('secret'));
        $factory = self::createStub(ProviderFactory::class);
        $factory->method('providerId')->willReturn(ProviderId::fromString('cloudflare'));
        $factory->method('create')->willReturn($client);
        $providers = new ProviderRegistry($factory);

        if ($bindings === null) {
            $bindings = self::createStub(BindingRepository::class);
            $bindings->method('findByZoneName')->willReturn(null);
            $bindings->method('findByDomainId')->willReturn(null);
            $bindings->method('save')->willThrowException(new InvalidArgumentException('save is not expected'));
        }

        $authorization = new BindingAuthorization();

        return new CaptureZone(
            $domains,
            $clients,
            $bindings,
            $this->pending,
            new BindDomain($providers, $connections, $credentials, $bindings, $domains, $clients, $authorization, $this->pending, new InMemoryPanelZone()),
            new SyncBinding(
                $providers,
                $connections,
                $credentials,
                $bindings,
                $domains,
                $clients,
                self::createStub(DnsZoneRepository::class),
                $authorization,
                self::createStub(ZoneLock::class),
                self::createStub(SyncRunRepository::class),
                new InMemoryRecordProxy(),
                new InMemoryProviderOutages(),
            ),
        );
    }

    private function binding(BindingStatus $status): DomainBinding
    {
        return new DomainBinding(
            BindingId::fromInt(3),
            DomainId::fromInt(10),
            $this->connectionId(),
            ProviderZoneId::fromString('zone-1'),
            $this->zone,
            BindingMode::Export,
            $status,
            ClientId::fromInt(self::ADMIN),
            ClientId::fromInt(self::ADMIN),
            true,
            false,
            null,
            null,
        );
    }

    private function connectionId(): ConnectionId
    {
        return ConnectionId::fromString('0123456789abcdef0123456789abcdef');
    }
}
