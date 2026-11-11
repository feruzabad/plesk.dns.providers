<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;

/**
 * Removes connections whose owner was deleted in Plesk or is no longer an
 * administrator or reseller.
 *
 * Connections are never transferred to another account, so the stored
 * credentials must not outlive their owner. Bindings that used the connection
 * are removed with it, which leaves the domains on Plesk DNS and free to be
 * bound by their current hosting provider. Provider zones are kept.
 */
final readonly class RemoveOwnerlessConnections
{
    public function __construct(
        private ClientHierarchyRepository $clients,
        private ConnectionRepository $connections,
        private CredentialVault $credentials,
        private BindingRepository $bindings,
    ) {
    }

    /**
     * @return int number of connections removed
     */
    public function run(): int
    {
        $hierarchy = $this->clients->load();

        if ($hierarchy->isEmpty()) {
            // Plesk always has an administrator. An empty result is a failed
            // read, not a reason to delete every connection.
            return 0;
        }

        $removed = 0;

        foreach ($this->connections->listAll() as $connection) {
            if ($hierarchy->canOwnConnections($connection->ownerClientId)) {
                continue;
            }

            foreach ($this->bindings->listByConnection($connection->id) as $binding) {
                $this->bindings->delete($binding);
            }

            $this->credentials->forget($connection->id);
            $this->connections->delete($connection->id);
            $removed++;
        }

        return $removed;
    }
}
