<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Application\ProviderRegistry;
use PleskExt\DnsProviders\Application\SyncBinding;
use PleskExt\DnsProviders\Application\SyncRetry;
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
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\RecordFailure;
use PleskExt\DnsProviders\Domain\RecordFailureCollection;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordPlan;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Domain\UnsupportedRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;
use PleskExt\DnsProviders\Domain\Zone;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Domain\ZoneStatus;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use PleskExt\DnsProviders\Port\DomainRepository;
use PleskExt\DnsProviders\Port\Exception\ProviderException;
use PleskExt\DnsProviders\Port\Exception\ProviderUnavailable;
use PleskExt\DnsProviders\Port\Exception\ProviderUnreachable;
use PleskExt\DnsProviders\Port\ProviderClient;
use PleskExt\DnsProviders\Port\ProviderFactory;
use PleskExt\DnsProviders\Port\SyncRunRepository;
use PleskExt\DnsProviders\Port\ZoneLock;

final class SyncBindingTest extends TestCase
{
    private const ADMIN = 1;

    private InMemoryBindings $bindings;

    private ZoneName $zone;

    /** @var list<bool> proxy default of every policy the panel zone was read with */
    private array $proxyDefaults = [];

    private int $applied = 0;

    private bool $lockFree = true;

    private bool $domainExists = true;

    private bool $domainLookupFails = false;

    /** Whether Plesk serves the domain's zone as a secondary. */
    private bool $secondary = false;

    /** @var Closure(): void */
    private Closure $whileLocking;

    /** @var Closure(): void */
    private Closure $whileApplying;

    /** Records of the panel zone that cannot be read. */
    private UnsupportedRecordCollection $unreadable;

    /** What the provider was told to keep, from the last call. */
    private ?UnsupportedRecordCollection $passedUnreadable = null;

    private ApplyResult $applyResult;

    /** @var list<array{string, int}> status and failure count of every recorded run */
    private array $runs = [];

    private InMemoryProviderOutages $outages;

    /** How often the provider was asked for the zone. */
    private int $lookups = 0;

    /** Whether Plesk serves DNS for the domain. */
    private bool $dnsEnabled = true;

    /** The account that owns the connection. */
    private int $connectionOwner = self::ADMIN;

    /** Records of the panel zone. */
    private ?RecordSet $panelRecords = null;

    /** @var array{desired: RecordSet, nameserverHosts: list<string>}|null what the last plan was asked for */
    private ?array $planned = null;

    /** Whether the provider still has the bound zone. */
    private bool $providerZoneExists = true;

    /** What the provider throws instead of answering. */
    private ?ProviderException $providerFailure = null;

    protected function setUp(): void
    {
        $this->zone = ZoneName::fromString('example.com');
        $this->bindings = new InMemoryBindings();
        $this->bindings->save($this->binding());
        $this->whileLocking = static function (): void {
        };
        $this->whileApplying = static function (): void {
        };
        $this->unreadable = new UnsupportedRecordCollection();
        $this->applyResult = ApplyResult::empty();
        $this->outages = new InMemoryProviderOutages();
    }

    public function testReportsAPanelRecordThatCannotBeRead(): void
    {
        $this->unreadable = new UnsupportedRecordCollection(new UnsupportedRecord(
            RecordName::fromString('_long.example.com'),
            'TXT',
            'The value is too long.',
        ));

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(BindingStatus::Error, $this->stored()->status);
        self::assertSame('TXT _long.example.com: The value is too long.', $this->stored()->lastError);
        self::assertSame(1, $this->passedUnreadable?->count(), 'The provider must keep the live records of that name.');
        self::assertSame([['error', 1]], $this->runs);
    }

    public function testNamesTheRecordsTheProviderRejected(): void
    {
        $reason = 'TTL 30 is outside the allowed range 60..86400.';
        $this->applyResult = new ApplyResult(0, 0, 0, 0, new RecordFailureCollection(
            new RecordFailure(RecordFactory::a('www.example.com', '192.0.2.1', 30), $reason, false),
            new RecordFailure(RecordFactory::a('api.example.com', '192.0.2.2', 30), $reason, false),
        ));

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(BindingStatus::Error, $this->stored()->status);
        self::assertSame('A www.example.com: ' . $reason . ' (+1 more)', $this->stored()->lastError);
        self::assertSame([['error', 2]], $this->runs);
    }

    public function testUsesTheBindingAsStoredWhenTheLockIsTaken(): void
    {
        // The proxy default is changed while this synchronization waits for
        // the lock.
        $this->whileLocking = function (): void {
            $this->bindings->save($this->stored()->withProxy(true));
        };

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame([true], $this->proxyDefaults);
    }

    public function testKeepsASettingSavedWhileTheProviderIsCalled(): void
    {
        $this->whileApplying = function (): void {
            $this->bindings->save($this->stored()->withProxy(true));
        };

        $this->syncBinding()->syncForZone($this->zone);

        self::assertTrue($this->stored()->proxyWebRecords);
        self::assertSame(BindingStatus::Active, $this->stored()->status);
    }

    public function testDoesNotSynchronizeABindingRemovedWhileWaitingForTheLock(): void
    {
        $this->whileLocking = function (): void {
            $this->bindings->delete($this->stored());
        };

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(0, $this->applied);
        self::assertSame([], $this->bindings->rows);
    }

    public function testAChangeDuringARunningSynchronizationIsQueued(): void
    {
        $this->bindings->saveStatus($this->stored()->withStatus(BindingStatus::Active));
        $this->lockFree = false;

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(0, $this->applied);
        self::assertSame(BindingStatus::Active, $this->stored()->status, 'The running synchronization owns the status.');
        self::assertSame([1 => true], $this->bindings->resyncRequested);
        self::assertCount(1, $this->bindings->listForRetry(new DateTimeImmutable()));
    }

    public function testRunsOnceMoreForAChangeThatArrivedMeanwhile(): void
    {
        $this->whileApplying = function (): void {
            if ($this->applied === 1) {
                $this->bindings->requestResync($this->stored());
            }
        };

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(2, $this->applied);
        self::assertSame([], $this->bindings->resyncRequested);
        self::assertCount(0, $this->bindings->listForRetry(new DateTimeImmutable()));
    }

    public function testLeavesARequestToTheRetryTaskAfterTheLastRound(): void
    {
        $this->whileApplying = function (): void {
            $this->bindings->requestResync($this->stored());
        };

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(3, $this->applied);
        self::assertSame([1 => true], $this->bindings->resyncRequested);
        self::assertCount(1, $this->bindings->listForRetry(new DateTimeImmutable()));
    }

    public function testRemovesABindingWhoseDomainIsGone(): void
    {
        $this->domainExists = false;

        $this->retry()->run();

        self::assertSame(0, $this->applied);
        self::assertSame([], $this->bindings->rows);
    }

    public function testAFailingRetryMovesTheBindingBehindTheOthers(): void
    {
        $this->bindings->save($this->binding(2, 'second.example'));
        $this->domainLookupFails = true;
        $retry = $this->retry();

        $retry->run(1);
        self::assertSame('second.example', $this->bindings->listForRetry(new DateTimeImmutable(), 1)->all()[0]->zoneName->value);
        self::assertSame('Domain lookup failed.', $this->stored()->lastError);
    }

    public function testChecksAZoneWaitingForActivationOnlyOnceAnHour(): void
    {
        // The last synchronization succeeded; the provider has not activated
        // the zone yet because its name servers are not delegated.
        $this->bindings->saveStatus($this->stored()->withStatus(
            BindingStatus::Pending,
            null,
            new DateTimeImmutable('-50 minutes'),
        ));

        $this->retry()->run();

        self::assertSame(0, $this->applied);
    }

    public function testChecksAZoneWaitingForActivationAgainAfterAnHour(): void
    {
        $this->bindings->saveStatus($this->stored()->withStatus(
            BindingStatus::Pending,
            null,
            new DateTimeImmutable('-70 minutes'),
        ));

        $this->retry()->run();

        self::assertSame(1, $this->applied);
    }

    public function testRetriesAWaitingChangeOfAZoneThatIsNotActiveYet(): void
    {
        // Synchronized a moment ago, then a change was held back.
        $this->bindings->saveStatus($this->stored()->withStatus(
            BindingStatus::Pending,
            UserError::STORED_PREFIX . 'noteSyncPaused',
            new DateTimeImmutable('-1 minute'),
        ));

        $this->retry()->run();

        self::assertSame(1, $this->applied);
    }

    public function testRetriesABindingThatWasNeverSynchronized(): void
    {
        $this->bindings->saveStatus($this->stored()->withStatus(BindingStatus::Pending));

        $this->retry()->run();

        self::assertSame(1, $this->applied);
    }

    public function testNotesThatTheProviderCouldNotBeReached(): void
    {
        $this->providerFailure = new ProviderUnreachable('Cloudflare could not be reached: cURL error 28: Connection timed out.', true);

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(BindingStatus::Error, $this->stored()->status);
        self::assertNotNull($this->outages->lastRecorded($this->cloudflare()));
    }

    public function testAnErrorAnswerOfTheProviderIsNoOutage(): void
    {
        $this->providerFailure = new ProviderUnavailable('Cloudflare returned an error.', true);

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(BindingStatus::Error, $this->stored()->status);
        self::assertNull($this->outages->lastRecorded($this->cloudflare()));
    }

    public function testLeavesAPanelChangeToTheRetryWhileTheProviderIsUnreachable(): void
    {
        $this->outages->record($this->cloudflare(), new DateTimeImmutable('-1 minute'));

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(0, $this->lookups, 'The change must not wait for the provider again.');
        self::assertSame(BindingStatus::Pending, $this->stored()->status);
        self::assertSame(UserError::STORED_PREFIX . 'noteProviderUnreachable', $this->stored()->lastError);
        self::assertSame([1 => true], $this->bindings->resyncRequested, 'A running synchronization must not hide the change.');
        self::assertSame([['queued', 0]], $this->runs);
    }

    public function testTriesTheProviderAgainAfterFiveMinutes(): void
    {
        $this->outages->record($this->cloudflare(), new DateTimeImmutable('-6 minutes'));

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(1, $this->applied);
        self::assertNull($this->outages->lastRecorded($this->cloudflare()), 'The provider answered.');
    }

    public function testPausesAZoneThatPleskServesAsSecondary(): void
    {
        // Its records come from another primary server, so Plesk's copy is
        // not the zone. Switching it back to primary resumes.
        $this->secondary = true;

        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(0, $this->lookups);
        self::assertSame(BindingStatus::Disabled, $this->stored()->status);
        self::assertSame('i18n:noteDnsSecondary', $this->stored()->lastError);

        $this->secondary = false;
        $this->syncBinding()->syncForZone($this->zone);

        self::assertSame(1, $this->applied);
        self::assertSame(BindingStatus::Active, $this->stored()->status);
    }

    public function testTheRetryTaskStopsAskingAProviderItFoundUnreachable(): void
    {
        // Every further attempt would wait for the connection timeout again.
        $this->bindings->save($this->binding(2, 'second.example'));
        $this->providerFailure = new ProviderUnreachable('Cloudflare could not be reached: cURL error 28: Connection timed out.', true);

        $this->retry()->run();

        self::assertSame(1, $this->lookups);
        self::assertSame('earlier failure', $this->bindings->findByZoneName(ZoneName::fromString('second.example'))?->lastError);
    }

    public function testTheNextRetryRunAsksTheProviderAgain(): void
    {
        $this->bindings->save($this->binding(2, 'second.example'));
        $this->providerFailure = new ProviderUnreachable('Cloudflare could not be reached: cURL error 28: Connection timed out.', true);
        $this->retry()->run();

        $this->providerFailure = null;
        $this->retry()->run();

        self::assertSame(3, $this->lookups);
        self::assertSame(2, $this->applied);
    }

    public function testTheRetryTaskTriesTheProviderDuringAnOutage(): void
    {
        $this->outages->record($this->cloudflare(), new DateTimeImmutable('-1 minute'));

        $this->retry()->run();

        self::assertSame(1, $this->applied);
        self::assertSame(BindingStatus::Active, $this->stored()->status);
        self::assertNull($this->outages->lastRecorded($this->cloudflare()));
    }

    public function testComparesWithTheArgumentsOfASynchronization(): void
    {
        $this->unreadable = new UnsupportedRecordCollection(new UnsupportedRecord(
            RecordName::fromString('_long.example.com'),
            'TXT',
            'The value is too long.',
        ));
        // Plesk's own name servers and their address records stay out, as
        // in a synchronization.
        $this->panelRecords = RecordSet::fromRecords(
            RecordFactory::a('www.example.com', '192.0.2.10'),
            RecordFactory::ns('example.com', 'ns1.example.com'),
            RecordFactory::a('ns1.example.com', '192.0.2.1'),
        );
        $this->bindings->save($this->stored()->withProxy(true));
        $this->whileLocking = static function (): void {
            self::fail('A comparison only reads; it does not wait for the zone lock.');
        };

        $plan = $this->syncBinding()->compareAsActor($this->admin(), DomainId::fromInt(10));

        self::assertSame(1, $this->passedUnreadable?->count(), 'The provider must keep the live records of that name.');
        self::assertSame(1, $plan->unreadable->count(), 'The page shows what cannot be synchronized.');
        self::assertSame([true], $this->proxyDefaults, 'The binding\'s proxy default applies.');
        self::assertNotNull($this->planned);
        self::assertSame(
            ['www.example.com'],
            array_map(static fn (Record $record): string => $record->name->value, $this->planned['desired']->all()),
        );
        self::assertSame(['ns1.example.com'], $this->planned['nameserverHosts']);
        self::assertSame(0, $this->applied);
        self::assertSame([], $this->runs);
        self::assertSame('earlier failure', $this->stored()->lastError);
    }

    public function testComparesOnlyForTheAccountThatManagesTheBinding(): void
    {
        $other = new Actor(ClientId::fromInt(2), ClientType::Reseller, true);

        try {
            $this->syncBinding()->compareAsActor($other, DomainId::fromInt(10));
            self::fail('Another account must not see the provider zone.');
        } catch (UserError $error) {
            self::assertSame('errorOtherAccount', $error->messageKey);
        }

        self::assertSame(0, $this->lookups);
    }

    public function testDoesNotCompareAZoneThatPleskServesAsSecondary(): void
    {
        $this->secondary = true;

        try {
            $this->syncBinding()->compareAsActor($this->admin(), DomainId::fromInt(10));
            self::fail('Plesk\'s copy of a secondary zone is not the zone.');
        } catch (UserError $error) {
            self::assertSame('noteDnsSecondary', $error->messageKey);
        }

        self::assertSame(0, $this->lookups);
    }

    public function testDoesNotCompareForAnAccountWithoutAccessToTheExtension(): void
    {
        $reseller = new Actor(ClientId::fromInt(self::ADMIN), ClientType::Reseller, false);

        try {
            $this->syncBinding()->compareAsActor($reseller, DomainId::fromInt(10));
            self::fail('An account without DNS management must not see the provider zone.');
        } catch (UserError $error) {
            self::assertSame('errorInspectDomains', $error->messageKey);
        }

        self::assertSame(0, $this->lookups);
    }

    public function testDoesNotCompareABindingThatNoLongerBelongsToTheConnectionOwner(): void
    {
        // The domain's hosting provider is no longer the connection owner.
        $this->connectionOwner = 5;

        try {
            $this->syncBinding()->compareAsActor($this->admin(), DomainId::fromInt(10));
            self::fail('The connection owner must not read the zone of a domain it no longer hosts.');
        } catch (UserError $error) {
            self::assertSame('noteOrphaned', $error->messageKey);
        }

        self::assertSame(0, $this->lookups);
    }

    public function testDoesNotCompareAZoneWhoseDnsIsDisabled(): void
    {
        $this->dnsEnabled = false;

        try {
            $this->syncBinding()->compareAsActor($this->admin(), DomainId::fromInt(10));
            self::fail('There is no Plesk zone to compare.');
        } catch (UserError $error) {
            self::assertSame('noteDnsDisabled', $error->messageKey);
        }

        self::assertSame(0, $this->lookups);
    }

    public function testReportsAProviderZoneThatIsGoneWhenComparing(): void
    {
        $this->providerZoneExists = false;

        try {
            $this->syncBinding()->compareAsActor($this->admin(), DomainId::fromInt(10));
            self::fail('There is nothing to compare with.');
        } catch (UserError $error) {
            self::assertSame('noteProviderZoneMissing', $error->messageKey);
        }
    }

    private function admin(): Actor
    {
        return new Actor(ClientId::fromInt(self::ADMIN), ClientType::Admin, true);
    }

    private function syncBinding(): SyncBinding
    {
        $hierarchy = new ClientHierarchy(new ClientNode(ClientId::fromInt(self::ADMIN), ClientType::Admin, null));
        $domain = new PleskDomain(
            DomainId::fromInt(10),
            $this->zone,
            ClientId::fromInt(self::ADMIN),
            ClientId::fromInt(self::ADMIN),
            $this->dnsEnabled,
            dnsSecondary: $this->secondary,
        );

        $client = self::createStub(ProviderClient::class);
        $client->method('findZone')->willReturnCallback(function (): ?ProviderZone {
            $this->lookups++;

            if ($this->providerFailure !== null) {
                throw $this->providerFailure;
            }

            if (!$this->providerZoneExists) {
                return null;
            }

            return new ProviderZone(
                ProviderZoneId::fromString('zone-1'),
                $this->zone,
                ProviderAccountId::fromString('account-1'),
                ZoneStatus::Active,
                new NameserverSet(),
            );
        });
        $client->method('applyRecords')->willReturnCallback(function (
            ProviderZone $zone,
            RecordSet $desired,
            array $nameserverHosts = [],
            ?UnsupportedRecordCollection $unreadable = null,
        ): ApplyResult {
            $this->applied++;
            $this->passedUnreadable = $unreadable;
            ($this->whileApplying)();

            return $this->applyResult;
        });
        $client->method('planRecords')->willReturnCallback(function (
            ProviderZone $zone,
            RecordSet $desired,
            array $nameserverHosts = [],
            ?UnsupportedRecordCollection $unreadable = null,
        ): RecordPlan {
            $this->passedUnreadable = $unreadable;
            $this->planned = [
                'desired' => $desired,
                'nameserverHosts' => array_values(array_filter($nameserverHosts, 'is_string')),
            ];

            return RecordPlan::empty();
        });
        $factory = self::createStub(ProviderFactory::class);
        $factory->method('providerId')->willReturn(ProviderId::fromString('cloudflare'));
        $factory->method('create')->willReturn($client);

        $domains = self::createStub(DomainRepository::class);
        $domains->method('find')->willReturnCallback(function () use ($domain): ?PleskDomain {
            if ($this->domainLookupFails) {
                throw new RuntimeException('Domain lookup failed.');
            }

            return $this->domainExists ? $domain : null;
        });
        $clients = self::createStub(ClientHierarchyRepository::class);
        $clients->method('load')->willReturn($hierarchy);
        $connections = $this->connections();
        $credentials = self::createStub(CredentialVault::class);
        $credentials->method('reveal')->willReturn(Secret::fromString('secret'));
        $dnsZones = self::createStub(DnsZoneRepository::class);
        $dnsZones->method('load')->willReturnCallback(function (ZoneName $name, ?ProxyPolicy $proxy = null): Zone {
            $this->proxyDefaults[] = $proxy !== null && $proxy->default;

            return new Zone($name, $this->panelRecords ?? RecordSet::fromRecords(), $this->unreadable);
        });
        $syncRuns = self::createStub(SyncRunRepository::class);
        $syncRuns->method('record')->willReturnCallback(function (
            DomainId $domainId,
            ?BindingId $bindingId,
            string $trigger,
            string $status,
            ApplyResult $result,
        ): void {
            $this->runs[] = [$status, $result->failureCount()];
        });
        $lock = self::createStub(ZoneLock::class);
        $lock->method('acquire')->willReturnCallback(function (): bool {
            ($this->whileLocking)();

            return $this->lockFree;
        });

        return new SyncBinding(
            new ProviderRegistry($factory),
            $connections,
            $credentials,
            $this->bindings,
            $domains,
            $clients,
            $dnsZones,
            new BindingAuthorization(),
            $lock,
            $syncRuns,
            new InMemoryRecordProxy(),
            $this->outages,
        );
    }

    private function retry(): SyncRetry
    {
        return new SyncRetry($this->bindings, $this->syncBinding(), $this->connections(), $this->outages);
    }

    private function connections(): ConnectionRepository
    {
        $connections = self::createStub(ConnectionRepository::class);
        $connections->method('find')->willReturn(new ProviderConnection(
            $this->connectionId(),
            ProviderId::fromString('cloudflare'),
            ClientId::fromInt($this->connectionOwner),
            'Test',
            ProviderAccountId::fromString('account-1'),
            ConnectionStatus::Active,
        ));

        return $connections;
    }

    private function stored(): DomainBinding
    {
        $binding = $this->bindings->findByDomainId(DomainId::fromInt(10));
        self::assertNotNull($binding);

        return $binding;
    }

    private function binding(int $id = 1, string $zone = 'example.com'): DomainBinding
    {
        return new DomainBinding(
            BindingId::fromInt($id),
            DomainId::fromInt(9 + $id),
            $this->connectionId(),
            ProviderZoneId::fromString('zone-' . $id),
            ZoneName::fromString($zone),
            BindingMode::Export,
            BindingStatus::Error,
            ClientId::fromInt(self::ADMIN),
            ClientId::fromInt(self::ADMIN),
            true,
            false,
            'earlier failure',
            null,
        );
    }

    private function cloudflare(): ProviderId
    {
        return ProviderId::fromString('cloudflare');
    }

    private function connectionId(): ConnectionId
    {
        return ConnectionId::fromString('0123456789abcdef0123456789abcdef');
    }
}
