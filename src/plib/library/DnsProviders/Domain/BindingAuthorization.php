<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class BindingAuthorization
{
    public function canBind(
        Actor $actor,
        ProviderConnection $connection,
        ClientId $domainOwner,
        ClientHierarchy $hierarchy,
    ): bool {
        if (!$actor->canAccessExtension()) {
            return false;
        }

        if (!$connection->ownerClientId->equals($actor->clientId)) {
            return false;
        }

        return $this->isValidBinding($connection, $domainOwner, $hierarchy);
    }

    /**
     * A binding made by an account that no longer hosts the domain. It can
     * never synchronize again, so the current hosting provider may replace it.
     */
    public function isSuperseded(
        DomainBinding $binding,
        ClientId $domainOwner,
        ClientHierarchy $hierarchy,
    ): bool {
        return !$binding->managedByClientId->equals($hierarchy->hostingProvider($domainOwner));
    }

    public function isValidBinding(
        ProviderConnection $connection,
        ClientId $domainOwner,
        ClientHierarchy $hierarchy,
    ): bool {
        return $connection->ownerClientId->equals($hierarchy->hostingProvider($domainOwner));
    }
}
