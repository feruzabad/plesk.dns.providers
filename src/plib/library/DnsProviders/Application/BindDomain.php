<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\BindingAuthorization;
use PleskExt\DnsProviders\Domain\BindingMode;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\DomainRepository;
use PleskExt\DnsProviders\Port\PendingBindingRepository;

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
    ) {
    }

    /**
     * In import mode the provider zone must already exist; it is never created.
     */
    public function bind(
        Actor $actor,
        DomainId $domainId,
        ConnectionId $connectionId,
        bool $proxyWebRecords = false,
        BindingMode $mode = BindingMode::Export,
    ): DomainBinding {
        if (!$actor->canAccessExtension()) {
            throw new InvalidArgumentException('The current account cannot bind domains.');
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

        return $this->bindForHostingProvider($actor->clientId, $domainId, $connectionId, $proxyWebRecords, $mode);
    }

    public function bindForHostingProvider(
        ClientId $managedBy,
        DomainId $domainId,
        ConnectionId $connectionId,
        bool $proxyWebRecords = false,
        BindingMode $mode = BindingMode::Export,
    ): DomainBinding {
        $domain = $this->domains->find($domainId);

        if ($domain === null) {
            throw new InvalidArgumentException('The Plesk domain was not found.');
        }

        if (!$domain->dnsEnabled) {
            throw new InvalidArgumentException('The domain does not have an active Plesk DNS zone.');
        }

        $connection = $this->connections->find($connectionId);

        if ($connection === null) {
            throw new InvalidArgumentException('The provider connection was not found.');
        }

        $hierarchy = $this->clients->load();

        if (!$connection->ownerClientId->equals($managedBy) || !$this->authorization->isValidBinding($connection, $domain->ownerClientId, $hierarchy)) {
            throw new InvalidArgumentException('The connection cannot be used for this domain.');
        }

        $existing = $this->bindings->findByDomainId($domainId);

        if ($existing !== null) {
            if (!$this->authorization->isSuperseded($existing, $domain->ownerClientId, $hierarchy)) {
                throw new InvalidArgumentException('The domain already has a provider binding.');
            }

            // Left behind by the previous hosting provider after the domain
            // moved. Nothing is transferred: the old provider zone and the old
            // connection stay with their owner.
            $this->bindings->delete($existing);
        }

        $factory = $this->providers->get($connection->providerId);
        $secret = $this->credentials->reveal($connection->id);
        $client = $factory->create($connection, $secret);
        $zone = $client->findZone($domain->name, $connection->externalAccountId);

        if ($zone === null) {
            if ($mode === BindingMode::Import) {
                throw new InvalidArgumentException('The provider has no zone for this domain to import.');
            }

            if ($connection->externalAccountId === null) {
                throw new InvalidArgumentException('The connection has no Cloudflare account selected.');
            }

            $zone = $client->createZone($connection->externalAccountId, $domain->name);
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
}
