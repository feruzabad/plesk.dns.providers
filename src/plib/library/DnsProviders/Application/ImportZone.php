<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use Closure;
use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\BindingAuthorization;
use PleskExt\DnsProviders\Domain\BindingMode;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\PleskDomain;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordFailure;
use PleskExt\DnsProviders\Domain\RecordSetDiff;
use PleskExt\DnsProviders\Domain\ZoneImportPlan;
use PleskExt\DnsProviders\Domain\ZoneImportResult;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use PleskExt\DnsProviders\Port\DnsZoneWriter;
use PleskExt\DnsProviders\Port\DomainRepository;
use PleskExt\DnsProviders\Port\Exception\ZoneWriteFailed;
use PleskExt\DnsProviders\Port\ProviderClient;

/**
 * Takes over a zone that already exists at the provider.
 *
 * The panel zone is rewritten to match the provider zone and is then verified.
 * The domain is bound only when the panel zone reproduces the provider zone, so
 * the first synchronization cannot add or delete provider records. From then
 * on the panel is the source of truth, as for any other binding.
 */
final readonly class ImportZone
{
    private const PROXY_OPTION = 'proxied';

    public function __construct(
        private ProviderRegistry $providers,
        private ConnectionRepository $connections,
        private CredentialVault $credentials,
        private BindingRepository $bindings,
        private DomainRepository $domains,
        private ClientHierarchyRepository $clients,
        private DnsZoneRepository $dnsZones,
        private DnsZoneWriter $zoneWriter,
        private BindingAuthorization $authorization,
        private BindDomain $bindDomain,
        private SyncBinding $syncBinding,
    ) {
    }

    public function plan(Actor $actor, DomainId $domainId, ConnectionId $connectionId, bool $proxyWebRecords): ZoneImportPlan
    {
        [$domain, $client] = $this->authorize($actor, $domainId, $connectionId);

        return $this->planFor($domain, $client, $connectionId, $proxyWebRecords);
    }

    /**
     * Writing is slow: the panel takes about a second per record. The
     * callback is told after every record how many of the planned writes are
     * done, so a background task can report progress.
     *
     * @param (Closure(int $done, int $total): void)|null $onProgress
     */
    public function import(
        Actor $actor,
        DomainId $domainId,
        ConnectionId $connectionId,
        bool $proxyWebRecords,
        ?Closure $onProgress = null,
    ): ZoneImportResult {
        [$domain, $client] = $this->authorize($actor, $domainId, $connectionId);
        $plan = $this->planFor($domain, $client, $connectionId, $proxyWebRecords);
        $failures = [];
        $removed = 0;
        $added = 0;
        $done = 0;
        $total = count($plan->toRemove) + count($plan->toAdd);

        // Remove first: a record to add can conflict with one that has to go,
        // for example a CNAME replacing an A record of the same name.
        foreach ($plan->toRemove as $record) {
            if ($this->write($failures, $record, fn () => $this->zoneWriter->remove($domain->name, $record))) {
                $removed++;
            }

            if ($onProgress !== null) {
                $onProgress(++$done, $total);
            }
        }

        foreach ($plan->toAdd as $record) {
            if ($this->write($failures, $record, fn () => $this->zoneWriter->add($domain->name, $record))) {
                $added++;
            }

            if ($onProgress !== null) {
                $onProgress(++$done, $total);
            }
        }

        $remaining = $this->planFor($domain, $client, $connectionId, $proxyWebRecords);

        if (!$remaining->isInSync()) {
            return new ZoneImportResult(null, $remaining, $failures, $added, $removed);
        }

        $this->bindDomain->bind($actor, $domainId, $connectionId, $proxyWebRecords, BindingMode::Import);
        $binding = $this->syncBinding->syncAsActor($actor, $domainId, 'import');

        return new ZoneImportResult($binding, $remaining, $failures, $added, $removed);
    }

    /**
     * @return array{PleskDomain, ProviderClient}
     */
    private function authorize(Actor $actor, DomainId $domainId, ConnectionId $connectionId): array
    {
        if (!$actor->canAccessExtension()) {
            throw new InvalidArgumentException('The current account cannot import zones.');
        }

        $domain = $this->domains->find($domainId);

        if ($domain === null) {
            throw new InvalidArgumentException('The Plesk domain was not found.');
        }

        $connection = $this->connections->find($connectionId);

        if ($connection === null) {
            throw new InvalidArgumentException('The provider connection was not found.');
        }

        $hierarchy = $this->clients->load();

        if (!$this->authorization->canBind($actor, $connection, $domain->ownerClientId, $hierarchy)) {
            throw new InvalidArgumentException('The connection cannot be used for this domain.');
        }

        if (!$domain->dnsEnabled) {
            throw new InvalidArgumentException('The domain does not have an active Plesk DNS zone.');
        }

        $existing = $this->bindings->findByDomainId($domainId);

        // A binding left by a previous hosting provider is replaced on bind.
        if ($existing !== null && !$this->authorization->isSuperseded($existing, $domain->ownerClientId, $hierarchy)) {
            throw new InvalidArgumentException('The domain already has a provider binding.');
        }

        $client = $this->providers->get($connection->providerId)->create(
            $connection,
            $this->credentials->reveal($connection->id),
        );

        return [$domain, $client];
    }

    private function planFor(
        PleskDomain $domain,
        ProviderClient $client,
        ConnectionId $connectionId,
        bool $proxyWebRecords,
    ): ZoneImportPlan {
        $connection = $this->connections->find($connectionId);
        $providerZone = $client->findZone($domain->name, $connection?->externalAccountId);

        if ($providerZone === null) {
            throw new InvalidArgumentException('The provider has no zone for this domain to import.');
        }

        $snapshot = $client->snapshot($providerZone);
        $atProvider = $snapshot->records->withoutApexNameservers($domain->name);
        $inPanel = $this->dnsZones->load($domain->name, $proxyWebRecords)->records
            ->withoutApexNameservers($domain->name);
        $diff = RecordSetDiff::between($atProvider, $inPanel);
        $toAdd = $diff->toCreate;
        $toRemove = $diff->toDelete;
        $providerChanges = [];
        $panelRecords = $inPanel->indexed();

        foreach ($diff->toUpdate as $record) {
            $panelRecord = $panelRecords[$record->identityKey()];

            if ($panelRecord->ttl->equals($record->ttl)) {
                // Only an option differs. The panel has no per-record options,
                // so the provider record changes on the first synchronization.
                $providerChanges[] = $panelRecord;
                continue;
            }

            // The panel can store the TTL: rewrite the record with it.
            $toRemove[] = $panelRecord;
            $toAdd[] = $record;
        }

        $alreadyInPanel = $diff->unchanged + count($providerChanges);

        // A record that is still to be copied arrives in the panel with the
        // zone-wide setting too, so announce its change before it happens.
        foreach ($toAdd as $record) {
            if (
                $record->type()->isProxyable()
                && $record->options->boolOr(self::PROXY_OPTION, false) !== $proxyWebRecords
            ) {
                $providerChanges[] = $record;
            }
        }

        return new ZoneImportPlan(
            $providerZone,
            $toAdd,
            $toRemove,
            $providerChanges,
            $alreadyInPanel,
            $snapshot->unsupported,
        );
    }

    /**
     * @param list<RecordFailure> $failures
     * @param callable(): void $operation
     */
    private function write(array &$failures, Record $record, callable $operation): bool
    {
        try {
            $operation();

            return true;
        } catch (ZoneWriteFailed $exception) {
            $failures[] = new RecordFailure($record, $exception->getMessage(), false);

            return false;
        }
    }
}
