<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use Closure;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\BindingAuthorization;
use PleskExt\DnsProviders\Domain\BindingMode;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\PleskDomain;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordFailure;
use PleskExt\DnsProviders\Domain\RecordSetDiff;
use PleskExt\DnsProviders\Domain\RecordType;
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
use PleskExt\DnsProviders\Port\RecordProxyRepository;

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
        private RecordProxyRepository $recordProxy,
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
        foreach (self::dsFirst($plan->toRemove) as $record) {
            if ($this->write($failures, $record, fn () => $this->zoneWriter->remove($domain->name, $record))) {
                $removed++;
            }

            if ($onProgress !== null) {
                $onProgress(++$done, $total);
            }
        }

        foreach (self::dsLast($plan->toAdd) as $record) {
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

        $binding = $this->bindDomain->bind($actor, $domainId, $connectionId, $proxyWebRecords, BindingMode::Import);

        if ($binding->id !== null) {
            // Every host keeps the proxy state it has at the provider.
            $this->recordProxy->replace($binding->id, $remaining->proxiedByName);
        }

        $binding = $this->syncBinding->syncAsActor($actor, $domainId, 'import');

        return new ZoneImportResult($binding, $remaining, $failures, $added, $removed);
    }

    /**
     * @return array{PleskDomain, ProviderClient}
     */
    private function authorize(Actor $actor, DomainId $domainId, ConnectionId $connectionId): array
    {
        if (!$actor->canAccessExtension()) {
            throw new UserError('errorImportZones');
        }

        $domain = $this->domains->find($domainId);

        if ($domain === null) {
            throw new UserError('errorDomainNotFound');
        }

        $connection = $this->connections->find($connectionId);

        if ($connection === null) {
            throw new UserError('errorConnectionNotFound');
        }

        $hierarchy = $this->clients->load();

        if (!$this->authorization->canBind($actor, $connection, $domain->ownerClientId, $hierarchy)) {
            throw new UserError('errorConnectionNotUsable');
        }

        if (!$domain->dnsEnabled) {
            throw new UserError('errorDnsZoneMissing');
        }

        $existing = $this->bindings->findByDomainId($domainId);

        // A binding left by a previous hosting provider is replaced on bind.
        if ($existing !== null && !$this->authorization->isSuperseded($existing, $domain->ownerClientId, $hierarchy)) {
            throw new UserError('errorAlreadyBound');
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
            throw new UserError('errorNoProviderZone');
        }

        $panel = $this->dnsZones->load($domain->name, new ProxyPolicy($proxyWebRecords));

        foreach ($panel->unreadable as $record) {
            // The import replaces the panel zone, but a record that cannot
            // be read can neither be compared nor removed.
            throw new UserError('errorImportUnreadable', [
                'record' => $record->recordType . ' ' . $record->name->value,
                'reason' => $record->reason,
            ]);
        }

        $snapshot = $client->snapshot($providerZone);
        $panelZone = $panel->records;
        // The name-server host names of either side are left out on both
        // sides. Plesk cannot remove its own glue records, and the
        // synchronization does not touch provider records at those names.
        $glueNames = array_values(array_unique([
            ...$snapshot->records->apexNameserverNames($domain->name),
            ...$panelZone->apexNameserverNames($domain->name),
        ]));
        $atProvider = $snapshot->records
            ->withoutAddressRecordsAt($glueNames)
            ->withoutApexNameservers($domain->name);
        $proxiedByName = [];

        foreach ($atProvider as $record) {
            if ($record->type()->isProxyable()) {
                $proxiedByName[$record->name->value] = $record->options->boolOr(self::PROXY_OPTION, false);
            }
        }

        // The panel zone is read with the provider's own proxy states, so a
        // proxied record is not a difference. The chosen setting is only the
        // default for records added later.
        $inPanel = $this->dnsZones->load($domain->name, new ProxyPolicy($proxyWebRecords, $proxiedByName))->records
            ->withoutAddressRecordsAt($glueNames)
            ->withoutApexNameservers($domain->name);
        $diff = RecordSetDiff::between($atProvider, $inPanel);
        $toAdd = $diff->toCreate;
        $toRemove = $diff->toDelete;
        $providerChanges = [];
        $panelRecords = $inPanel->indexed();

        foreach ($diff->toUpdate as $record) {
            $panelRecord = $panelRecords[$record->identityKey()];

            if ($panelRecord->ttl->equals($record->ttl)) {
                // Only an option differs: the provider proxies one address
                // record of this name and not another. A name has one proxy
                // state here, so the first synchronization aligns them.
                $providerChanges[] = $panelRecord;
                continue;
            }

            // The panel can store the TTL: rewrite the record with it.
            $toRemove[] = $panelRecord;
            $toAdd[] = $record;
        }

        $alreadyInPanel = $diff->unchanged + count($providerChanges);

        return new ZoneImportPlan(
            $providerZone,
            $toAdd,
            $toRemove,
            $providerChanges,
            $alreadyInPanel,
            $snapshot->unsupported,
            $proxiedByName,
        );
    }

    /**
     * A DS record is valid only next to the NS record of its name, and
     * Plesk's zone check rejects the zone in between. DS records are
     * therefore removed before and added after the other records.
     *
     * @param list<Record> $records
     * @return list<Record>
     */
    private static function dsFirst(array $records): array
    {
        return [...self::ofType($records, true), ...self::ofType($records, false)];
    }

    /**
     * @param list<Record> $records
     * @return list<Record>
     */
    private static function dsLast(array $records): array
    {
        return [...self::ofType($records, false), ...self::ofType($records, true)];
    }

    /**
     * @param list<Record> $records
     * @return list<Record>
     */
    private static function ofType(array $records, bool $ds): array
    {
        return array_values(array_filter(
            $records,
            static fn (Record $record): bool => ($record->type() === RecordType::DS) === $ds,
        ));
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
