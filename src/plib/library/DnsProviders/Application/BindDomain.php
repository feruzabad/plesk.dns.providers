<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\BindingAuthorization;
use PleskExt\DnsProviders\Domain\BindingMode;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\ProviderZone;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use PleskExt\DnsProviders\Port\DomainRepository;
use PleskExt\DnsProviders\Port\PendingBindingRepository;
use PleskExt\DnsProviders\Port\ProviderClient;

final readonly class BindDomain
{
    public function __construct(
        private ProviderRegistry $providers,
        private ConnectionRepository $connections,
        private CredentialVault $credentials,
        private BindingRepository $bindings,
        private DomainRepository $domains,
        private ClientHierarchyRepository $clients,
        private BindingAuthorization $authorization,
        private PendingBindingRepository $pendingBindings,
        private DnsZoneRepository $dnsZones,
    ) {
    }

    /**
     * In import mode the provider zone must already exist; it is never created.
     *
     * Binding makes the Plesk zone the source of truth. When the provider zone
     * already exists and its first synchronization would delete or change
     * records there, the bind is refused unless $replaceProviderRecords
     * confirms it. An import binds only once Plesk reproduces the provider
     * zone, so it is not asked.
     */
    public function bind(
        Actor $actor,
        DomainId $domainId,
        ConnectionId $connectionId,
        bool $proxyWebRecords = false,
        BindingMode $mode = BindingMode::Export,
        bool $replaceProviderRecords = false,
    ): DomainBinding {
        if (!$actor->canAccessExtension()) {
            throw new UserError('errorBindDomains');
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

        return $this->bindForHostingProvider(
            $actor->clientId,
            $domainId,
            $connectionId,
            $proxyWebRecords,
            $mode,
            $replaceProviderRecords,
        );
    }

    /**
     * The creation-time choice binds without a confirmation, so it is
     * refused for a provider zone whose records it would replace.
     */
    public function bindForHostingProvider(
        ClientId $managedBy,
        DomainId $domainId,
        ConnectionId $connectionId,
        bool $proxyWebRecords = false,
        BindingMode $mode = BindingMode::Export,
        bool $replaceProviderRecords = false,
    ): DomainBinding {
        $domain = $this->domains->find($domainId);

        if ($domain === null) {
            throw new UserError('errorDomainNotFound');
        }

        if (!$domain->dnsEnabled) {
            throw new UserError('errorDnsZoneMissing');
        }

        $connection = $this->connections->find($connectionId);

        if ($connection === null) {
            throw new UserError('errorConnectionNotFound');
        }

        $hierarchy = $this->clients->load();

        if (!$connection->ownerClientId->equals($managedBy) || !$this->authorization->isValidBinding($connection, $domain->ownerClientId, $hierarchy)) {
            throw new UserError('errorConnectionNotUsable');
        }

        $existing = $this->bindings->findByDomainId($domainId);

        if ($existing !== null && !$this->authorization->isSuperseded($existing, $domain->ownerClientId, $hierarchy)) {
            throw new UserError('errorAlreadyBound');
        }

        $factory = $this->providers->get($connection->providerId);
        $secret = $this->credentials->reveal($connection->id);
        $client = $factory->create($connection, $secret);
        $zone = $client->findZone($domain->name, $connection->externalAccountId);

        if ($zone === null) {
            if ($mode === BindingMode::Import) {
                throw new UserError('errorNoProviderZone');
            }

            if ($connection->externalAccountId === null) {
                throw new UserError('errorConnectionNoAccount');
            }

            $zone = $client->createZone($connection->externalAccountId, $domain->name);
        } elseif ($mode === BindingMode::Export && !$replaceProviderRecords) {
            $replaced = $this->providerRecordsToReplace($client, $zone, $domain->name, $proxyWebRecords);

            if ($replaced > 0) {
                throw new UserError(
                    'errorProviderZoneHasRecords',
                    ['count' => $replaced, 'zone' => $domain->name->value],
                    'noteProviderZoneHasRecords',
                );
            }
        }

        if ($existing !== null) {
            // Left behind by the previous hosting provider after the domain
            // moved. Nothing is transferred: the old provider zone and the old
            // connection stay with their owner.
            $this->bindings->delete($existing);
        }

        $binding = $this->bindings->save(new DomainBinding(
            null,
            $domain->id,
            $connection->id,
            $zone->id,
            $zone->name,
            $mode,
            BindingStatus::Pending,
            $managedBy,
            $domain->ownerClientId,
            true,
            $proxyWebRecords,
            null,
            null,
        ));

        // A bound domain no longer has an open or failed creation-time choice.
        $this->pendingBindings->deleteForZone($domain->name);

        return $binding;
    }

    /**
     * How many records of the provider zone the first synchronization would
     * delete or change. The provider plans it with the arguments the
     * synchronization uses, so what that leaves alone does not count.
     */
    private function providerRecordsToReplace(
        ProviderClient $client,
        ProviderZone $zone,
        ZoneName $name,
        bool $proxyWebRecords,
    ): int {
        $panel = $this->dnsZones->load($name, new ProxyPolicy($proxyWebRecords));
        $plan = $client->planRecords(
            $zone,
            $panel->recordsToSynchronize(),
            $panel->nameserverHosts(),
            $panel->unreadable,
        );

        return $plan->updated + $plan->deleted;
    }
}
