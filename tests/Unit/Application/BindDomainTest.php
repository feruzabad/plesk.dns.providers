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
use PleskExt\DnsProviders\Domain\RecordFailureCollection;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordPlan;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\RecordUpdate;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Domain\UnsupportedRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;
use PleskExt\DnsProviders\Domain\ZoneName;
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

    /** What the provider says the first synchronization would do. */
    private RecordPlan $plan;

    /** @var array{desired: RecordSet, nameserverHosts: list<string>, unreadable: ?UnsupportedRecordCollection}|null */
    private ?array $planned = null;

    protected function setUp(): void
    {
        $this->plan = RecordPlan::empty();
    }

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
        $this->plan = $this->plan(updated: 1, deleted: 1);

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
        $this->plan = $this->plan(updated: 1);

        $this->bindDomain(null)->bind(
            $this->reseller(),
            DomainId::fromInt(10),
            $this->connectionId(),
            replaceProviderRecords: true,
        );

        self::assertCount(1, $this->saved);
        self::assertNull($this->planned);
    }

    public function testCountsWhatTheFirstSynchronizationWouldUpdateOrDelete(): void
    {
        // Records the synchronization only adds replace nothing.
        $this->plan = $this->plan(created: 5, updated: 1, deleted: 2, unchanged: 3);

        try {
            $this->bindDomain(null)->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId());
            self::fail('Binding must ask before it changes records at the provider.');
        } catch (UserError $error) {
            self::assertSame(['count' => 3, 'zone' => 'moved.example'], $error->parameters);
        }
    }

    public function testQuotingRecordsAtTheProviderReplacesNothing(): void
    {
        $this->plan = $this->plan(unchanged: 2, formatOnly: 1);

        $this->bindDomain(null)->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId());

        self::assertCount(1, $this->saved);
    }

    public function testBindsAnExistingProviderZoneThatPleskAlreadyMatches(): void
    {
        $this->plan = $this->plan(created: 2, unchanged: 4);

        $this->bindDomain(null)->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId());

        self::assertCount(1, $this->saved);
    }

    public function testAsksTheProviderAboutWhatTheSynchronizationWouldSend(): void
    {
        // Plesk's apex name servers and their address records stay with the
        // provider; the records Plesk cannot read keep their live values; the
        // binding's proxy default applies.
        $this->panel = new InMemoryPanelZone(
            RecordFactory::a('www.moved.example', '192.0.2.10'),
            RecordFactory::ns('moved.example', 'ns1.moved.example'),
            RecordFactory::a('ns1.moved.example', '192.0.2.1'),
        );
        $this->panel->unreadable = [new UnsupportedRecord(RecordName::fromString('_long.moved.example'), 'TXT', 'Too long.')];

        $this->bindDomain(null)->bind($this->reseller(), DomainId::fromInt(10), $this->connectionId(), true);

        self::assertNotNull($this->planned);
        $desired = $this->planned['desired']->all();
        self::assertCount(1, $desired);
        self::assertSame('www.moved.example', $desired[0]->name->value);
        self::assertTrue($desired[0]->options->boolOr('proxied', false));
        self::assertSame(['ns1.moved.example'], $this->planned['nameserverHosts']);
        self::assertCount(1, $this->planned['unreadable'] ?? []);
    }

    public function testAnImportIsNotAskedAgain(): void
    {
        // The import binds only when Plesk reproduces the provider zone; only
        // proxy states may still differ.
        $this->plan = $this->plan(updated: 1);

        $this->bindDomain(null)->bind(
            $this->reseller(),
            DomainId::fromInt(10),
            $this->connectionId(),
            mode: BindingMode::Import,
        );

        self::assertCount(1, $this->saved);
        self::assertNull($this->planned);
    }

    public function testARefusedBindKeepsTheBindingLeftByThePreviousHostingProvider(): void
    {
        $this->plan = $this->plan(updated: 1);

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
        $client->method('planRecords')->willReturnCallback(
            function (ProviderZone $zone, RecordSet $desired, array $nameserverHosts = [], ?UnsupportedRecordCollection $unreadable = null): RecordPlan {
                $this->planned = [
                    'desired' => $desired,
                    'nameserverHosts' => array_values(array_filter($nameserverHosts, 'is_string')),
                    'unreadable' => $unreadable,
                ];

                return $this->plan;
            },
        );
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

    /**
     * A plan with the given number of records in each part.
     */
    private function plan(
        int $created = 0,
        int $updated = 0,
        int $deleted = 0,
        int $unchanged = 0,
        int $formatOnly = 0,
    ): RecordPlan {
        $record = static fn (int $index): Record => RecordFactory::a('host' . $index . '.moved.example', '192.0.2.10');
        $updates = [];

        for ($index = 0; $index < $updated + $formatOnly; $index++) {
            $updates[] = new RecordUpdate($record($index), $record($index), $index >= $updated);
        }

        return new RecordPlan(
            $created === 0 ? [] : array_map($record, range(1, $created)),
            $updates,
            $deleted === 0 ? [] : array_map($record, range(1, $deleted)),
            $unchanged,
            new RecordFailureCollection(),
        );
    }
}
