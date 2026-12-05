<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use DateTimeImmutable;
use InvalidArgumentException;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\ApplyResult;
use PleskExt\DnsProviders\Domain\BindingAuthorization;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\PleskDomain;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\ProviderZone;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\RecordPlan;
use PleskExt\DnsProviders\Domain\Zone;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use PleskExt\DnsProviders\Port\DomainRepository;
use PleskExt\DnsProviders\Port\Exception\ProviderException;
use PleskExt\DnsProviders\Port\Exception\ProviderUnreachable;
use PleskExt\DnsProviders\Port\ProviderOutageRepository;
use PleskExt\DnsProviders\Port\RecordProxyRepository;
use PleskExt\DnsProviders\Port\SyncRunRepository;
use PleskExt\DnsProviders\Port\ZoneLock;

final readonly class SyncBinding
{
    private const NOTE_SYNC_RUNNING = UserError::STORED_PREFIX . 'noteSyncRunning';
    private const NOTE_DNS_DISABLED = UserError::STORED_PREFIX . 'noteDnsDisabled';

    private const NOTE_DNS_SECONDARY = UserError::STORED_PREFIX . 'noteDnsSecondary';
    private const NOTE_PROVIDER_ZONE_MISSING = UserError::STORED_PREFIX . 'noteProviderZoneMissing';
    private const NOTE_ORPHANED = UserError::STORED_PREFIX . 'noteOrphaned';
    private const NOTE_PROVIDER_UNREACHABLE = UserError::STORED_PREFIX . 'noteProviderUnreachable';

    /**
     * How long DNS changes from Plesk are not sent to a provider that did not
     * answer. Plesk waits for every change, and the provider's timeout would
     * hold each one. The retry task, which runs every five minutes, still
     * tries the provider and ends the outage when it answers.
     */
    private const OUTAGE_WINDOW = '5 minutes';

    /**
     * Rounds one call runs at most while changes keep arriving. A request
     * left open after the last round is taken by the retry task.
     */
    private const MAX_ROUNDS = 3;

    public function __construct(
        private ProviderRegistry $providers,
        private ConnectionRepository $connections,
        private CredentialVault $credentials,
        private BindingRepository $bindings,
        private DomainRepository $domains,
        private ClientHierarchyRepository $clients,
        private DnsZoneRepository $dnsZones,
        private BindingAuthorization $authorization,
        private ZoneLock $lock,
        private SyncRunRepository $syncRuns,
        private RecordProxyRepository $recordProxy,
        private ProviderOutageRepository $outages,
    ) {
    }

    public function syncAsActor(Actor $actor, DomainId $domainId, string $trigger = 'manual'): DomainBinding
    {
        [$binding, $domain] = $this->managedBinding($actor, $domainId, 'errorSynchronizeDomains');

        return $this->sync($binding, $domain, $trigger);
    }

    /**
     * What a synchronization of the domain would do now, without doing it:
     * the provider is read, nothing is written or recorded.
     */
    public function compareAsActor(Actor $actor, DomainId $domainId): RecordPlan
    {
        [$binding, $domain] = $this->managedBinding($actor, $domainId, 'errorInspectDomains');

        if (!$domain->dnsEnabled || $domain->dnsSecondary) {
            throw new UserError($domain->dnsEnabled ? 'noteDnsSecondary' : 'noteDnsDisabled');
        }

        $connection = $this->connections->find($binding->connectionId);

        if (
            $connection === null
            || !$this->authorization->isValidBinding($connection, $domain->ownerClientId, $this->clients->load())
        ) {
            throw new UserError('noteOrphaned');
        }

        $client = $this->providers->get($connection->providerId)
            ->create($connection, $this->credentials->reveal($connection->id));
        $providerZone = $client->findZone($binding->zoneName, $connection->externalAccountId);

        if ($providerZone === null) {
            throw new UserError('noteProviderZoneMissing');
        }

        $panelZone = $this->panelZone($binding);

        return $client->planRecords(
            $providerZone,
            $panelZone->recordsToSynchronize(),
            $panelZone->nameserverHosts(),
            $panelZone->unreadable,
        )->withUnreadable($panelZone->unreadable);
    }

    /**
     * The trigger `backend` is a DNS change Plesk waits for; it is not sent
     * to a provider that just could not be reached.
     */
    public function syncForZone(ZoneName $zoneName, string $trigger = 'backend'): ?DomainBinding
    {
        $binding = $this->bindings->findByZoneName($zoneName);

        if ($binding === null) {
            return null;
        }

        $domain = $this->domains->find($binding->domainId);

        if ($domain === null) {
            // The domain was deleted without its deletion reaching the
            // extension. Like a deletion, this removes the binding and keeps
            // the provider zone.
            $this->bindings->delete($binding);

            return null;
        }

        $connection = $this->connections->find($binding->connectionId);

        if ($connection === null) {
            return $this->markOrphaned($binding);
        }

        if (!$this->authorization->isValidBinding($connection, $domain->ownerClientId, $this->clients->load())) {
            return $this->markOrphaned($binding);
        }

        if ($trigger === 'backend' && $this->isUnreachable($connection->providerId)) {
            return $this->leaveToRetry($binding, $domain, $trigger);
        }

        return $this->sync($binding, $domain, $trigger);
    }

    public function providerZoneAsActor(Actor $actor, DomainId $domainId): ?ProviderZone
    {
        if (!$actor->canAccessExtension()) {
            throw new UserError('errorInspectDomains');
        }

        $binding = $this->bindings->findByDomainId($domainId);

        if ($binding === null || !$binding->managedByClientId->equals($actor->clientId)) {
            return null;
        }

        $connection = $this->connections->find($binding->connectionId);

        if ($connection === null) {
            return null;
        }

        $factory = $this->providers->get($connection->providerId);

        return $factory->create($connection, $this->credentials->reveal($connection->id))
            ->findZone($binding->zoneName, $connection->externalAccountId);
    }

    private function sync(DomainBinding $binding, PleskDomain $domain, string $trigger): DomainBinding
    {
        if (!$this->lock->acquire($binding->zoneName)) {
            // Another synchronization of this zone is running and may have
            // read the zone before this change. It runs once more when it
            // ends; the retry task covers a request it no longer sees. The
            // status stays with the running synchronization.
            $this->bindings->requestResync($binding);
            $this->syncRuns->record(
                $domain->id,
                $binding->id,
                $trigger,
                'queued',
                ApplyResult::empty(),
                self::NOTE_SYNC_RUNNING,
            );

            return $binding;
        }

        try {
            for ($round = 1; ; $round++) {
                // The binding was read before the lock was taken, possibly
                // while another synchronization or a settings change was
                // writing it.
                $current = $this->reread($binding);

                if ($current === null) {
                    return $binding;
                }

                // This round reads the zone after the open request was made.
                $this->bindings->takeResyncRequest($current);
                $binding = $this->syncLocked($current, $domain, $trigger);

                if ($round >= self::MAX_ROUNDS || !$this->bindings->takeResyncRequest($binding)) {
                    return $binding;
                }
            }
        } finally {
            $this->lock->release($binding->zoneName);
        }
    }

    private function syncLocked(DomainBinding $binding, PleskDomain $domain, string $trigger): DomainBinding
    {
        if (!$domain->dnsEnabled || $domain->dnsSecondary) {
            // A secondary zone holds the records of another primary server;
            // Plesk's stored copy is not the zone. Plesk sends the zone again
            // when it is switched back to primary or its DNS service on.
            $message = $domain->dnsEnabled ? self::NOTE_DNS_SECONDARY : self::NOTE_DNS_DISABLED;

            return $this->saveAndRecord(
                $binding->withStatus(BindingStatus::Disabled, $message),
                $domain,
                $trigger,
                ApplyResult::empty(),
                $message,
            );
        }

        $connection = $this->connections->find($binding->connectionId);

        if ($connection === null) {
            return $this->markOrphaned($binding);
        }

        if (!$this->authorization->isValidBinding($connection, $domain->ownerClientId, $this->clients->load())) {
            return $this->markOrphaned($binding);
        }

        try {
            $factory = $this->providers->get($connection->providerId);
            $client = $factory->create($connection, $this->credentials->reveal($connection->id));
            $providerZone = $client->findZone($binding->zoneName, $connection->externalAccountId);
            $this->outages->clear($connection->providerId);

            if ($providerZone === null) {
                $message = self::NOTE_PROVIDER_ZONE_MISSING;

                return $this->saveAndRecord(
                    $binding->withStatus(BindingStatus::Error, $message),
                    $domain,
                    $trigger,
                    ApplyResult::empty(),
                    $message,
                );
            }

            $panelZone = $this->panelZone($binding);
            // Records at the names of Plesk's own name servers are not
            // synchronized, so the provider's records at those names are
            // left alone instead of being deleted. The same holds for the
            // names of panel records that could not be read; they count as
            // failures, so the binding shows them.
            $result = $client->applyRecords(
                $providerZone,
                $panelZone->recordsToSynchronize(),
                $panelZone->nameserverHosts(),
                $panelZone->unreadable,
            )->withUnreadable($panelZone->unreadable);
            $lastError = $this->failureSummary($result);
            $status = match (true) {
                $lastError !== null => BindingStatus::Error,
                $providerZone->isActive() => BindingStatus::Active,
                default => BindingStatus::Pending,
            };

            return $this->saveAndRecord(
                $binding->withStatus(
                    $status,
                    $lastError,
                    $lastError === null ? new DateTimeImmutable() : null,
                ),
                $domain,
                $trigger,
                $result,
                $lastError,
            );
        } catch (ProviderException|InvalidArgumentException $exception) {
            if ($exception instanceof ProviderUnreachable) {
                $this->outages->record($connection->providerId, new DateTimeImmutable());
            }

            $message = $exception instanceof UserError ? $exception->storedMessage() : $exception->getMessage();

            return $this->saveAndRecord(
                $binding->withStatus(BindingStatus::Error, $message),
                $domain,
                $trigger,
                ApplyResult::empty(),
                $message,
            );
        }
    }

    private function isUnreachable(ProviderId $providerId): bool
    {
        $last = $this->outages->lastRecorded($providerId);

        return $last !== null && $last > new DateTimeImmutable('-' . self::OUTAGE_WINDOW);
    }

    /**
     * Leaves a change to the retry task without asking the provider. A
     * synchronization of the zone that is running meanwhile writes its own
     * status, so it is also asked to run once more.
     */
    private function leaveToRetry(DomainBinding $binding, PleskDomain $domain, string $trigger): DomainBinding
    {
        $message = self::NOTE_PROVIDER_UNREACHABLE;
        $this->bindings->requestResync($binding);
        $waiting = $this->saveStatus($binding->withStatus(BindingStatus::Pending, $message));
        $this->syncRuns->record($domain->id, $waiting->id, $trigger, 'queued', ApplyResult::empty(), $message);

        return $waiting;
    }

    /**
     * The first record that was not synchronized, with its reason and the
     * number of further failures; null when every record was.
     */
    private function failureSummary(ApplyResult $result): ?string
    {
        $messages = [];

        foreach ($result->unreadable as $record) {
            $messages[] = sprintf('%s %s: %s', $record->recordType, $record->name->value, $record->reason);
        }

        foreach ($result->failures as $failure) {
            $messages[] = sprintf(
                '%s %s: %s',
                $failure->record->type()->value,
                $failure->record->name->value,
                $failure->reason,
            );
        }

        return match (count($messages)) {
            0 => null,
            1 => $messages[0],
            default => sprintf('%s (+%d more)', $messages[0], count($messages) - 1),
        };
    }

    /**
     * The stored state of the binding, or null when it was removed or
     * replaced by another binding meanwhile.
     */
    private function reread(DomainBinding $binding): ?DomainBinding
    {
        if ($binding->id === null) {
            return $binding;
        }

        $current = $this->bindings->findByDomainId($binding->domainId);

        if ($current === null || $current->id === null || $current->id->value !== $binding->id->value) {
            return null;
        }

        return $current;
    }

    /**
     * The binding's account manages it, and its domain exists.
     *
     * @return array{DomainBinding, PleskDomain}
     */
    private function managedBinding(Actor $actor, DomainId $domainId, string $deniedKey): array
    {
        if (!$actor->canAccessExtension()) {
            throw new UserError($deniedKey);
        }

        $binding = $this->bindings->findByDomainId($domainId);

        if ($binding === null) {
            throw new UserError('errorNotBound');
        }

        if (!$binding->managedByClientId->equals($actor->clientId)) {
            throw new UserError('errorOtherAccount');
        }

        $domain = $this->domains->find($domainId);

        if ($domain === null) {
            throw new UserError('errorDomainNotFound');
        }

        return [$binding, $domain];
    }

    /**
     * The Plesk zone as the synchronization sends it, so that a comparison
     * and a synchronization see the same records.
     */
    private function panelZone(DomainBinding $binding): Zone
    {
        return $this->dnsZones->load($binding->zoneName, $this->proxyPolicy($binding));
    }

    private function proxyPolicy(DomainBinding $binding): ProxyPolicy
    {
        return new ProxyPolicy(
            $binding->proxyWebRecords,
            $binding->id === null ? [] : $this->recordProxy->choices($binding->id),
        );
    }

    private function saveAndRecord(
        DomainBinding $binding,
        PleskDomain $domain,
        string $trigger,
        ApplyResult $result,
        ?string $error,
    ): DomainBinding {
        $saved = $this->saveStatus($binding);
        $this->syncRuns->record(
            $domain->id,
            $saved->id,
            $trigger,
            $error === null ? 'success' : 'error',
            $result,
            $error,
        );

        return $saved;
    }

    private function markOrphaned(DomainBinding $binding): DomainBinding
    {
        return $this->saveStatus($binding->withStatus(
            BindingStatus::Orphaned,
            self::NOTE_ORPHANED,
        ));
    }

    /**
     * Only the status columns are written, so a setting saved by another
     * request while this synchronization ran is not reverted.
     */
    private function saveStatus(DomainBinding $binding): DomainBinding
    {
        if ($binding->id === null) {
            return $this->bindings->save($binding);
        }

        $this->bindings->saveStatus($binding);

        return $binding;
    }
}
