<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;

final readonly class UnbindDomain
{
    public function __construct(
        private BindingRepository $bindings,
        private ProviderRegistry $providers,
        private ConnectionRepository $connections,
        private CredentialVault $credentials,
    ) {
    }

    /**
     * Stops synchronizing the domain. The provider zone is kept unless its
     * deletion is requested explicitly.
     *
     * When the zone cannot be deleted, the binding is kept too, so the request
     * can be repeated.
     */
    public function unbind(Actor $actor, DomainId $domainId, bool $deleteProviderZone = false): bool
    {
        if (!$actor->canAccessExtension()) {
            throw new InvalidArgumentException('The current account cannot unbind domains.');
        }

        $binding = $this->bindings->findByDomainId($domainId);

        if ($binding === null) {
            return false;
        }

        if (!$binding->managedByClientId->equals($actor->clientId)) {
            throw new InvalidArgumentException('The binding belongs to another account.');
        }

        if ($deleteProviderZone) {
            $this->deleteProviderZone($binding);
        }

        $this->bindings->delete($binding);

        return true;
    }

    private function deleteProviderZone(DomainBinding $binding): void
    {
        $connection = $this->connections->find($binding->connectionId);

        if ($connection === null) {
            throw new InvalidArgumentException('The provider zone cannot be deleted: the connection no longer exists.');
        }

        $client = $this->providers->get($connection->providerId)->create(
            $connection,
            $this->credentials->reveal($connection->id),
        );
        $zone = $client->findZone($binding->zoneName, $connection->externalAccountId);

        if ($zone === null) {
            // Already gone at the provider.
            return;
        }

        if (!$zone->id->equals($binding->providerZoneId)) {
            // The zone was deleted and created again outside the extension.
            // It is not the zone this binding managed.
            throw new InvalidArgumentException(
                'The provider zone was not deleted: it is not the zone this domain was bound to.',
            );
        }

        $client->deleteZone($zone);
    }
}
