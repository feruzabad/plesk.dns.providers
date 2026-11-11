<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use DateTimeImmutable;
use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\ApplyResult;
use PleskExt\DnsProviders\Domain\BindingAuthorization;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\PleskDomain;
use PleskExt\DnsProviders\Domain\ProviderZone;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use PleskExt\DnsProviders\Port\DomainRepository;
use PleskExt\DnsProviders\Port\Exception\ProviderException;
use PleskExt\DnsProviders\Port\RecordProxyRepository;
use PleskExt\DnsProviders\Port\SyncRunRepository;
use PleskExt\DnsProviders\Port\ZoneLock;

final readonly class SyncBinding
{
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
    ) {
    }

    public function syncAsActor(Actor $actor, DomainId $domainId, string $trigger = 'manual'): DomainBinding
    {
        if (!$actor->canAccessExtension()) {
            throw new InvalidArgumentException('The current account cannot synchronize domains.');
        }

        $binding = $this->bindings->findByDomainId($domainId);

        if ($binding === null) {
            throw new InvalidArgumentException('The domain is not bound to a provider.');
        }

        if (!$binding->managedByClientId->equals($actor->clientId)) {
            throw new InvalidArgumentException('The binding belongs to another account.');
        }

        $domain = $this->domains->find($domainId);

        if ($domain === null) {
            throw new InvalidArgumentException('The Plesk domain was not found.');
        }

        return $this->sync($binding, $domain, $trigger);
    }

    public function syncForZone(ZoneName $zoneName, string $trigger = 'backend'): ?DomainBinding
    {
        $binding = $this->bindings->findByZoneName($zoneName);

        if ($binding === null) {
            return null;
        }

        $domain = $this->domains->find($binding->domainId);

        if ($domain === null) {
            return null;
        }

        $connection = $this->connections->find($binding->connectionId);

        if ($connection === null) {
            return $this->markOrphaned($binding);
        }

        if (!$this->authorization->isValidBinding($connection, $domain->ownerClientId, $this->clients->load())) {
            return $this->markOrphaned($binding);
        }

        return $this->sync($binding, $domain, $trigger);
    }

    public function providerZoneAsActor(Actor $actor, DomainId $domainId): ?ProviderZone
    {
        if (!$actor->canAccessExtension()) {
            throw new InvalidArgumentException('The current account cannot inspect domains.');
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
            $message = 'Another synchronization is already running for this zone.';

            return $this->saveAndRecord(
                $binding->withStatus(BindingStatus::Error, $message),
                $domain,
                $trigger,
                ApplyResult::empty(),
                $message,
            );
        }

        try {
            return $this->syncLocked($binding, $domain, $trigger);
        } finally {
            $this->lock->release($binding->zoneName);
        }
    }

    private function syncLocked(DomainBinding $binding, PleskDomain $domain, string $trigger): DomainBinding
    {
        if (!$domain->dnsEnabled) {
            $message = 'The Plesk DNS zone is disabled.';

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

            if ($providerZone === null) {
                $message = 'The provider zone was not found.';

                return $this->saveAndRecord(
                    $binding->withStatus(BindingStatus::Error, $message),
                    $domain,
                    $trigger,
                    ApplyResult::empty(),
                    $message,
                );
            }

            $result = $client->applyRecords($providerZone, $this->dnsZones->load($binding->zoneName, $this->proxyPolicy($binding))->records);
            $status = $providerZone->isActive() ? BindingStatus::Active : BindingStatus::Pending;
            $lastError = null;

            if ($result->hasFailures()) {
                $status = BindingStatus::Error;

                foreach ($result->failures as $failure) {
                    $lastError = $failure->reason;
                    break;
                }
            }

            return $this->saveAndRecord(
                $binding->withStatus(
                    $status,
                    $lastError,
                    $result->hasFailures() ? null : new DateTimeImmutable(),
                ),
                $domain,
                $trigger,
                $result,
                $lastError,
            );
        } catch (ProviderException|InvalidArgumentException $exception) {
            $message = $exception->getMessage();

            return $this->saveAndRecord(
                $binding->withStatus(BindingStatus::Error, $message),
                $domain,
                $trigger,
                ApplyResult::empty(),
                $message,
            );
        }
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
        $saved = $this->bindings->save($binding);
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
        return $this->bindings->save($binding->withStatus(
            BindingStatus::Orphaned,
            'The domain is no longer hosted by the connection owner.',
        ));
    }
}
