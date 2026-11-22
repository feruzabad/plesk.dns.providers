<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Application\BindDomain;
use PleskExt\DnsProviders\Application\ProviderRegistry;
use PleskExt\DnsProviders\Domain\Actor;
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
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Domain\ZoneSnapshot;
use PleskExt\DnsProviders\Domain\ZoneStatus;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\DomainRepository;
use PleskExt\DnsProviders\Port\ProviderClient;
use PleskExt\DnsProviders\Port\ProviderFactory;

/**
 * The domain belongs to a customer of reseller 2. It used to be hosted by the
 * administrator, or by reseller 5.
 */
final class BindDomainTest extends TestCase
{
    private const RESELLER = 2;
    private const CUSTOMER = 4;

    /** @var list<int> */
    private array $deleted = [];

    /** @var list<DomainBinding> */
    private array $saved = [];

    /** The Plesk zone of the domain. */
    private ?InMemoryPanelZone $panel = null;

    /** @var list<Record> records of the existing provider zone */
    private array $providerRecords = [];

    public function testCurrentHostingProviderReplacesABindingLeftByThePreviousOne(): void
    {
        $bindDomain = $this->bindDomain($this->binding(7, managedBy: 1));

        $binding = $bindDomain->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId());

        self::assertSame([7], $this->deleted);
        self::assertCount(1, $this->saved);
        self::assertSame(self::RESELLER, $binding->managedByClientId->value);
        self::assertSame(BindingStatus::Pending, $binding->status);
    }

    public function testAnExistingBindingOfTheCurrentHostingProviderIsNotReplaced(): void
    {
        $bindDomain = $this->bindDomain($this->binding(8, managedBy: self::RESELLER));

        try {
            $bindDomain->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId());
            self::fail('A second binding must be refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertInstanceOf(UserError::class, $exception);
            self::assertSame('errorAlreadyBound', $exception->messageKey);
        }

        self::assertSame([], $this->deleted);
        self::assertSame([], $this->saved);
    }

    public function testThePreviousHostingProviderCannotBindAgain(): void
    {
        // Reseller 5 no longer hosts the domain and tries to use its own connection.
        $bindDomain = $this->bindDomain(null, connectionOwner: 5);
        $previous = new Actor(ClientId::fromInt(5), ClientType::Reseller, true);

        $this->expectException(InvalidArgumentException::class);

        $bindDomain->bind($previous, DomainId::fromInt(10), $this->connectionId());
    }

    public function testAsksBeforeReplacingTheRecordsOfAnExistingProviderZone(): void
    {
        $this->panel = new InMemoryPanelZone(RecordFactory::a('www.moved.example', '192.0.2.10'));
        $this->providerRecords = [
            RecordFactory::a('www.moved.example', '192.0.2.99'),
            RecordFactory::mx('moved.example', 10, 'mail.moved.example'),
        ];

        try {
            $this->bindDomain(null)->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId());
            self::fail('Binding must ask before it replaces records at the provider.');
        } catch (UserError $error) {
            self::assertSame('errorProviderZoneHasRecords', $error->messageKey);
            self::assertSame(['count' => 2, 'zone' => 'moved.example'], $error->parameters);
            self::assertSame('i18n:noteProviderZoneHasRecords', $error->storedMessage());
        }

        self::assertSame([], $this->saved);
    }

    public function testReplacesTheRecordsOfAnExistingProviderZoneWhenConfirmed(): void
    {
        $this->panel = new InMemoryPanelZone(RecordFactory::a('www.moved.example', '192.0.2.10'));
        $this->providerRecords = [RecordFactory::a('www.moved.example', '192.0.2.99')];

        $this->bindDomain(null)->bind(
            $this->reseller(),
            DomainId::fromInt(10),
            $this->connectionId(),
            replaceProviderRecords: true,
        );

        self::assertCount(1, $this->saved);
    }

    public function testCountsAProviderRecordThatTheSynchronizationWouldChange(): void
    {
        // Plesk has the same record, but the binding's default would stop
        // proxying it.
        $this->panel = new InMemoryPanelZone(RecordFactory::a('www.moved.example', '192.0.2.10'));
        $this->providerRecords = [RecordFactory::a('www.moved.example', '192.0.2.10', null, true)];

        try {
            $this->bindDomain(null)->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId());
            self::fail('Binding must ask before it changes records at the provider.');
        } catch (UserError $error) {
            self::assertSame(['count' => 1, 'zone' => 'moved.example'], $error->parameters);
        }
    }

    public function testBindsAnExistingProviderZoneThatPleskAlreadyMatches(): void
    {
        // What the synchronization leaves alone does not count: the provider's
        // own name servers, address records at either side's name-server host
        // names, and the records of a Plesk record that cannot be read.
        $this->panel = new InMemoryPanelZone(
            RecordFactory::a('www.moved.example', '192.0.2.10'),
            RecordFactory::ns('moved.example', 'ns1.moved.example'),
            RecordFactory::a('ns1.moved.example', '192.0.2.1'),
        );
        $this->panel->unreadable = [new UnsupportedRecord(RecordName::fromString('_long.moved.example'), 'TXT', 'Too long.')];
        $this->providerRecords = [
            RecordFactory::a('www.moved.example', '192.0.2.10'),
            RecordFactory::ns('moved.example', 'kristin.ns.cloudflare.com'),
            RecordFactory::a('kristin.ns.cloudflare.com', '192.0.2.200'),
            RecordFactory::a('ns1.moved.example', '192.0.2.250'),
            new TxtRecord(RecordName::fromString('_long.moved.example'), Ttl::auto(), 'the live value'),
        ];

        $this->bindDomain(null)->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId());

        self::assertCount(1, $this->saved);
    }

    public function testAnImportIsNotAskedAgain(): void
    {
        // The import binds only when Plesk reproduces the provider zone; only
        // proxy states may still differ.
        $this->panel = new InMemoryPanelZone(RecordFactory::a('www.moved.example', '192.0.2.10'));
        $this->providerRecords = [RecordFactory::a('www.moved.example', '192.0.2.10', null, true)];

        $this->bindDomain(null)->bind(
            $this->reseller(),
            DomainId::fromInt(10),
            $this->connectionId(),
            mode: BindingMode::Import,
        );

        self::assertCount(1, $this->saved);
    }

    public function testARefusedBindKeepsTheBindingLeftByThePreviousHostingProvider(): void
    {
        $this->providerRecords = [RecordFactory::a('www.moved.example', '192.0.2.99')];

        try {
            $this->bindDomain($this->binding(7, managedBy: 1))->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId());
            self::fail('Binding must ask before it replaces records at the provider.');
        } catch (UserError $error) {
            self::assertSame('errorProviderZoneHasRecords', $error->messageKey);
        }

        self::assertSame([], $this->deleted);
    }

    private function bindDomain(?DomainBinding $existing, int $connectionOwner = self::RESELLER): BindDomain
    {
        $zone = ZoneName::fromString('moved.example');
        $hierarchy = new ClientHierarchy(
            new ClientNode(ClientId::fromInt(1), ClientType::Admin, null),
            new ClientNode(ClientId::fromInt(self::RESELLER), ClientType::Reseller, ClientId::fromInt(1)),
            new ClientNode(ClientId::fromInt(self::CUSTOMER), ClientType::Customer, ClientId::fromInt(self::RESELLER)),
            new ClientNode(ClientId::fromInt(5), ClientType::Reseller, ClientId::fromInt(1)),
        );

        $domains = self::createStub(DomainRepository::class);
        $domains->method('find')->willReturn(new PleskDomain(
            DomainId::fromInt(10),
            $zone,
            ClientId::fromInt(self::CUSTOMER),
            ClientId::fromInt(self::RESELLER),
            true,
        ));
        $clients = self::createStub(ClientHierarchyRepository::class);
        $clients->method('load')->willReturn($hierarchy);
        $connections = self::createStub(ConnectionRepository::class);
        $connections->method('find')->willReturn(new ProviderConnection(
            $this->connectionId(),
            ProviderId::fromString('cloudflare'),
            ClientId::fromInt($connectionOwner),
            'Test',
            ProviderAccountId::fromString('account-1'),
            ConnectionStatus::Active,
        ));
        $credentials = self::createStub(CredentialVault::class);
        $credentials->method('reveal')->willReturn(Secret::fromString('secret'));

        $client = self::createStub(ProviderClient::class);
        $client->method('findZone')->willReturn(new ProviderZone(
            ProviderZoneId::fromString('zone-1'),
            $zone,
            ProviderAccountId::fromString('account-1'),
            ZoneStatus::Active,
            new NameserverSet(),
        ));
        $client->method('snapshot')->willReturnCallback(fn (): ZoneSnapshot => new ZoneSnapshot(
            RecordSet::fromRecords(...$this->providerRecords),
            new UnsupportedRecordCollection(),
        ));
        $factory = self::createStub(ProviderFactory::class);
        $factory->method('providerId')->willReturn(ProviderId::fromString('cloudflare'));
        $factory->method('create')->willReturn($client);

        $bindings = self::createStub(BindingRepository::class);
        $bindings->method('findByDomainId')->willReturn($existing);
        $bindings->method('delete')->willReturnCallback(function (DomainBinding $binding): void {
            $this->deleted[] = $binding->id === null ? 0 : $binding->id->value;
        });
        $bindings->method('save')->willReturnCallback(function (DomainBinding $binding): DomainBinding {
            $this->saved[] = $binding;

            return $binding;
        });

        return new BindDomain(
            new ProviderRegistry($factory),
            $connections,
            $credentials,
            $bindings,
            $domains,
            $clients,
            new BindingAuthorization(),
            new InMemoryPendingBindings(),
            $this->panel ?? new InMemoryPanelZone(),
        );
    }

    private function binding(int $id, int $managedBy): DomainBinding
    {
        return new DomainBinding(
            BindingId::fromInt($id),
            DomainId::fromInt(10),
            ConnectionId::fromString('ffffffffffffffffffffffffffffffff'),
            ProviderZoneId::fromString('old-zone'),
            ZoneName::fromString('moved.example'),
            BindingMode::Export,
            BindingStatus::Orphaned,
            ClientId::fromInt($managedBy),
            ClientId::fromInt(self::CUSTOMER),
            true,
            false,
            null,
            null,
        );
    }

    private function reseller(): Actor
    {
        return new Actor(ClientId::fromInt(self::RESELLER), ClientType::Reseller, true);
    }

    private function connectionId(): ConnectionId
    {
        return ConnectionId::fromString('0123456789abcdef0123456789abcdef');
    }
}
