<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Application\BindDomain;
use PleskExt\DnsProviders\Application\ImportZone;
use PleskExt\DnsProviders\Application\ProviderRegistry;
use PleskExt\DnsProviders\Application\SyncBinding;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\ApplyResult;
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
use PleskExt\DnsProviders\Port\SyncRunRepository;
use PleskExt\DnsProviders\Port\ZoneLock;

final class ImportZoneTest extends TestCase
{
    private const ADMIN = 1;
    private const RESELLER = 2;

    private ZoneName $zone;
    private ?DomainBinding $savedBinding = null;
    private int $providerApplies = 0;
    private InMemoryRecordProxy $recordProxy;

    /** @var list<int> */
    private array $deletedBindings = [];

    protected function setUp(): void
    {
        $this->recordProxy = new InMemoryRecordProxy();
        $this->zone = ZoneName::fromString('example.com');
    }

    public function testReplacesThePanelZoneAndBindsInImportMode(): void
    {
        $panel = new InMemoryPanelZone(
            RecordFactory::ns('example.com', 'ns1.panel.test'),
            RecordFactory::a('example.com', '203.0.113.1'),
            RecordFactory::a('webmail.example.com', '203.0.113.1'),
            RecordFactory::mx('example.com', 10, 'mail.example.net'),
        );
        $provider = [
            RecordFactory::ns('example.com', 'kristin.ns.provider.test'),
            RecordFactory::a('example.com', '192.0.2.10'),
            RecordFactory::a('www.example.com', '192.0.2.10'),
            RecordFactory::mx('example.com', 10, 'mail.example.net'),
        ];

        $result = $this->importZone($panel, $provider)->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertTrue($result->isBound());
        self::assertSame(BindingMode::Import, $this->savedBinding?->mode);
        self::assertSame(2, $result->added);
        self::assertSame(2, $result->removed);
        self::assertSame(
            ['remove A example.com', 'remove A webmail.example.com', 'add A example.com', 'add A www.example.com'],
            $panel->log,
        );
        self::assertSame(
            ['NS example.com', 'MX example.com', 'A example.com', 'A www.example.com'],
            $this->describe($panel->load($this->zone)->records),
        );
        self::assertSame(1, $this->providerApplies, 'The first synchronization runs once, after the bind.');
    }

    public function testDoesNotBindWhenThePanelRefusesARecord(): void
    {
        $panel = new InMemoryPanelZone();
        $panel->rejectedNames = ['odd.example.com'];
        $provider = [
            RecordFactory::a('www.example.com', '192.0.2.10'),
            RecordFactory::a('odd.example.com', '192.0.2.11'),
        ];

        $result = $this->importZone($panel, $provider)->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertFalse($result->isBound());
        self::assertNull($this->savedBinding);
        self::assertSame(0, $this->providerApplies, 'Nothing may be sent to the provider.');
        self::assertCount(1, $result->failures);
        self::assertSame('odd.example.com', $result->failures[0]->record->name->value);
        self::assertSame(['odd.example.com'], $this->names($result->remaining->toAdd));
    }

    public function testRewritesAPanelRecordWhoseTtlDiffers(): void
    {
        $panel = new InMemoryPanelZone(RecordFactory::a('www.example.com', '192.0.2.10'));
        $provider = [RecordFactory::a('www.example.com', '192.0.2.10', 300)];

        $result = $this->importZone($panel, $provider)->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertTrue($result->isBound());
        self::assertSame(['remove A www.example.com', 'add A www.example.com'], $panel->log);
        self::assertSame(300, $panel->load($this->zone)->records->all()[0]->ttl->seconds);
    }

    public function testEveryHostKeepsTheProxyStateItHasAtTheProvider(): void
    {
        $panel = new InMemoryPanelZone();
        $provider = [
            RecordFactory::a('www.example.com', '192.0.2.10', null, true),
            RecordFactory::a('mail.example.com', '192.0.2.11', null, false),
        ];
        $import = $this->importZone($panel, $provider);

        $plan = $import->plan($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);
        self::assertSame([], $plan->providerChanges, 'A proxied record is not a difference.');

        $result = $import->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertTrue($result->isBound());
        self::assertSame([], $result->remaining->providerChanges);
        self::assertSame(
            ['www.example.com' => true, 'mail.example.com' => false],
            $this->recordProxy->stored[1] ?? null,
            'The states are stored with the binding before the first synchronization.',
        );
    }

    public function testTheChosenDefaultDoesNotChangeImportedHosts(): void
    {
        $panel = new InMemoryPanelZone();
        $provider = [RecordFactory::a('mail.example.com', '192.0.2.11', null, false)];

        $result = $this->importZone($panel, $provider)->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), true);

        self::assertTrue($result->isBound());
        self::assertSame(['mail.example.com' => false], $this->recordProxy->stored[1] ?? null);
        self::assertTrue($this->currentBinding()?->proxyWebRecords);
    }

    public function testKeepsADelegationValidWhileRewritingIt(): void
    {
        // A DS record is only valid next to an NS record of the same name;
        // Plesk's zone check rejects the zone in between otherwise.
        $panel = new InMemoryPanelZone(
            RecordFactory::ns('old.example.com', 'ns1.example.net'),
            RecordFactory::ds('old.example.com'),
        );
        $provider = [
            RecordFactory::ds('new.example.com'),
            RecordFactory::ns('new.example.com', 'ns1.example.net'),
        ];

        $this->importZone($panel, $provider)->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertSame(
            ['remove DS old.example.com', 'remove NS old.example.com', 'add NS new.example.com', 'add DS new.example.com'],
            $panel->log,
        );
    }

    public function testRefusesWhilePleskHasARecordItCannotRead(): void
    {
        // The import replaces the Plesk zone, but a record the extension cannot
        // read can neither be compared nor removed.
        $panel = new InMemoryPanelZone();
        $panel->unreadable = [new UnsupportedRecord(RecordName::fromString('_long.example.com'), 'TXT', 'The value is too long.')];

        try {
            $this->importZone($panel, [RecordFactory::a('www.example.com', '192.0.2.10')])
                ->plan($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);
            self::fail('The import must not start.');
        } catch (UserError $error) {
            self::assertSame('errorImportUnreadable', $error->messageKey);
            self::assertSame(['record' => 'TXT _long.example.com', 'reason' => 'The value is too long.'], $error->parameters);
        }

        self::assertSame([], $panel->log);
    }

    public function testPlanWritesNothingAndListsUnsupportedProviderRecords(): void
    {
        $panel = new InMemoryPanelZone(RecordFactory::a('old.example.com', '203.0.113.1'));
        $unsupported = new UnsupportedRecord(RecordName::fromString('example.com'), 'LOC', 'Unsupported record type.');

        $plan = $this->importZone($panel, [RecordFactory::a('www.example.com', '192.0.2.10')], $unsupported)
            ->plan($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertSame([], $panel->log);
        self::assertNull($this->savedBinding);
        self::assertSame(['www.example.com'], $this->names($plan->toAdd));
        self::assertSame(['old.example.com'], $this->names($plan->toRemove));
        self::assertCount(1, $plan->unsupported);
        self::assertFalse($plan->isInSync());
    }

    public function testKeepsPanelNameserverGlueOutOfTheImport(): void
    {
        $panel = new InMemoryPanelZone(
            RecordFactory::ns('example.com', 'ns1.example.com'),
            RecordFactory::a('ns1.example.com', '203.0.113.1'),
            RecordFactory::a('old.example.com', '203.0.113.2'),
        );
        $provider = [RecordFactory::a('www.example.com', '192.0.2.10')];

        $plan = $this->importZone($panel, $provider)
            ->plan($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertSame(['old.example.com'], $this->names($plan->toRemove), 'Glue for the apex NS is infrastructure.');

        $result = $this->importZone($panel, $provider)->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertTrue($result->isBound());
        self::assertSame(['remove A old.example.com', 'add A www.example.com'], $panel->log);
        self::assertContains(
            'A ns1.example.com',
            $this->describe($panel->load($this->zone)->records),
        );
    }

    public function testIgnoresProviderRecordsAtThePanelsNameserverNames(): void
    {
        $panel = new InMemoryPanelZone(
            RecordFactory::ns('example.com', 'ns1.example.com'),
            RecordFactory::a('ns1.example.com', '203.0.113.1'),
        );
        // A zone moved from self-hosted DNS often keeps its old name-server
        // host at the provider, here with another address.
        $provider = [
            RecordFactory::a('ns1.example.com', '198.51.100.7'),
            RecordFactory::a('www.example.com', '192.0.2.10'),
        ];

        $plan = $this->importZone($panel, $provider)
            ->plan($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertSame(['www.example.com'], $this->names($plan->toAdd));
        self::assertSame([], $this->names($plan->toRemove));

        $result = $this->importZone($panel, $provider)->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertTrue($result->isBound());
        self::assertSame(['add A www.example.com'], $panel->log);
    }

    public function testReportsProgressAfterEveryWrittenRecord(): void
    {
        $panel = new InMemoryPanelZone(RecordFactory::a('old.example.com', '203.0.113.1'));
        $panel->rejectedNames = ['odd.example.com'];
        $provider = [
            RecordFactory::a('www.example.com', '192.0.2.10'),
            RecordFactory::a('odd.example.com', '192.0.2.11'),
        ];
        $progress = [];

        $this->importZone($panel, $provider)->import(
            $this->admin(),
            DomainId::fromInt(10),
            $this->connectionId(),
            false,
            static function (int $done, int $total) use (&$progress): void {
                $progress[] = $done . '/' . $total;
            },
        );

        self::assertSame(['1/3', '2/3', '3/3'], $progress, 'A refused record counts as processed.');
    }

    public function testReplacesABindingLeftByThePreviousHostingProvider(): void
    {
        $this->savedBinding = $this->binding(7, managedBy: self::RESELLER);
        $panel = new InMemoryPanelZone();
        $import = $this->importZone($panel, [RecordFactory::a('www.example.com', '192.0.2.10')]);

        $result = $import->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertTrue($result->isBound());
        self::assertSame([7], $this->deletedBindings);
        $binding = $this->currentBinding();
        self::assertNotNull($binding);
        self::assertSame(self::ADMIN, $binding->managedByClientId->value);
        self::assertSame(BindingMode::Import, $binding->mode);
        self::assertSame(1, $this->providerApplies);
    }

    public function testALeftBehindBindingSurvivesAnImportThatCannotBind(): void
    {
        $this->savedBinding = $this->binding(7, managedBy: self::RESELLER);
        $panel = new InMemoryPanelZone();
        $panel->rejectedNames = ['odd.example.com'];
        $import = $this->importZone($panel, [RecordFactory::a('odd.example.com', '192.0.2.11')]);

        $result = $import->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);

        self::assertFalse($result->isBound());
        self::assertSame([], $this->deletedBindings);
        self::assertSame(7, $this->currentBinding()?->id?->value);
        self::assertSame(0, $this->providerApplies);
    }

    public function testADomainBoundByItsCurrentHostingProviderCannotBeImported(): void
    {
        $this->savedBinding = $this->binding(8, managedBy: self::ADMIN);
        $panel = new InMemoryPanelZone();
        $import = $this->importZone($panel, [RecordFactory::a('www.example.com', '192.0.2.10')]);

        try {
            $import->import($this->admin(), DomainId::fromInt(10), $this->connectionId(), false);
            self::fail('A bound domain must not be imported.');
        } catch (InvalidArgumentException $exception) {
            self::assertInstanceOf(UserError::class, $exception);
            self::assertSame('errorAlreadyBound', $exception->messageKey);
        }

        self::assertSame([], $panel->log, 'The panel zone must not be touched.');
        self::assertSame([], $this->deletedBindings);
    }

    public function testAnotherAccountsConnectionCannotBeUsed(): void
    {
        $import = $this->importZone(new InMemoryPanelZone(), []);
        $reseller = new Actor(ClientId::fromInt(self::RESELLER), ClientType::Reseller, true);

        $this->expectException(InvalidArgumentException::class);

        $import->plan($reseller, DomainId::fromInt(10), $this->connectionId(), false);
    }

    /**
     * @param list<Record> $providerRecords
     */
    private function importZone(InMemoryPanelZone $panel, array $providerRecords, UnsupportedRecord ...$unsupported): ImportZone
    {
        $hierarchy = new ClientHierarchy(
            new ClientNode(ClientId::fromInt(self::ADMIN), ClientType::Admin, null),
            new ClientNode(ClientId::fromInt(self::RESELLER), ClientType::Reseller, ClientId::fromInt(self::ADMIN)),
        );
        $domain = new PleskDomain(
            DomainId::fromInt(10),
            $this->zone,
            ClientId::fromInt(self::ADMIN),
            ClientId::fromInt(self::ADMIN),
            true,
        );
        $connection = new ProviderConnection(
            $this->connectionId(),
            ProviderId::fromString('cloudflare'),
            ClientId::fromInt(self::ADMIN),
            'Test',
            ProviderAccountId::fromString('account-1'),
            ConnectionStatus::Active,
        );
        $providerZone = new ProviderZone(
            ProviderZoneId::fromString('zone-1'),
            $this->zone,
            ProviderAccountId::fromString('account-1'),
            ZoneStatus::Active,
            new NameserverSet(),
        );

        $client = self::createStub(ProviderClient::class);
        $client->method('findZone')->willReturn($providerZone);
        $client->method('snapshot')->willReturn(new ZoneSnapshot(
            RecordSet::fromIterable($providerRecords),
            new UnsupportedRecordCollection(...$unsupported),
        ));
        $client->method('applyRecords')->willReturnCallback(function (): ApplyResult {
            $this->providerApplies++;

            return ApplyResult::empty();
        });

        $domains = self::createStub(DomainRepository::class);
        $domains->method('find')->willReturn($domain);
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

        $bindings = self::createStub(BindingRepository::class);
        $bindings->method('findByDomainId')->willReturnCallback(fn (): ?DomainBinding => $this->savedBinding);
        $bindings->method('delete')->willReturnCallback(function (DomainBinding $binding): void {
            $this->deletedBindings[] = $binding->id->value ?? 0;
            $this->savedBinding = null;
        });
        $bindings->method('save')->willReturnCallback(function (DomainBinding $binding): DomainBinding {
            $this->savedBinding = $binding->id === null ? $binding->withId(BindingId::fromInt(1)) : $binding;

            return $this->savedBinding;
        });
        $bindings->method('saveStatus')->willReturnCallback(function (DomainBinding $binding): void {
            $this->savedBinding = $binding;
        });

        $lock = self::createStub(ZoneLock::class);
        $lock->method('acquire')->willReturn(true);
        $authorization = new BindingAuthorization();

        return new ImportZone(
            $providers,
            $connections,
            $credentials,
            $bindings,
            $domains,
            $clients,
            $panel,
            $panel,
            $authorization,
            new BindDomain($providers, $connections, $credentials, $bindings, $domains, $clients, $authorization, new InMemoryPendingBindings(), $panel),
            new SyncBinding(
                $providers,
                $connections,
                $credentials,
                $bindings,
                $domains,
                $clients,
                $panel,
                $authorization,
                $lock,
                self::createStub(SyncRunRepository::class),
                $this->recordProxy,
                new InMemoryProviderOutages(),
            ),
            $this->recordProxy,
        );
    }

    private function binding(int $id, int $managedBy): DomainBinding
    {
        return new DomainBinding(
            BindingId::fromInt($id),
            DomainId::fromInt(10),
            ConnectionId::fromString('fedcba9876543210fedcba9876543210'),
            ProviderZoneId::fromString('zone-old'),
            $this->zone,
            BindingMode::Export,
            BindingStatus::Orphaned,
            ClientId::fromInt($managedBy),
            ClientId::fromInt(self::ADMIN),
            true,
            false,
            null,
            null,
        );
    }

    private function currentBinding(): ?DomainBinding
    {
        return $this->savedBinding;
    }

    private function admin(): Actor
    {
        return new Actor(ClientId::fromInt(self::ADMIN), ClientType::Admin, true);
    }

    private function connectionId(): ConnectionId
    {
        return ConnectionId::fromString('0123456789abcdef0123456789abcdef');
    }

    /**
     * @return list<string>
     */
    private function describe(RecordSet $records): array
    {
        return array_map(
            static fn (Record $record): string => $record->type()->value . ' ' . $record->name->value,
            $records->all(),
        );
    }

    /**
     * @param list<Record> $records
     * @return list<string>
     */
    private function names(array $records): array
    {
        return array_map(static fn (Record $record): string => $record->name->value, $records);
    }
}
