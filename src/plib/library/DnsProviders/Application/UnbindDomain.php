<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use PleskExt\DnsProviders\Application\Exception\UserError;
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
            throw new UserError('errorUnbindDomains');
        }

        $binding = $this->bindings->findByDomainId($domainId);

        if ($binding === null) {
            return false;
        }

        if (!$binding->managedByClientId->equals($actor->clientId)) {
            throw new UserError('errorOtherAccount');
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
            throw new UserError('errorZoneDeleteNoConnection');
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
            throw new UserError('errorZoneChanged');
        }

        $client->deleteZone($zone);
    }
}
