<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\PendingBindingRepository;

/**
 * Removes a connection of the acting account together with its stored
 * credentials. Nothing is changed at the provider.
 *
 * A connection that still has bindings is not removed: its domains would stop
 * synchronizing without anyone having decided that.
 */
final readonly class RemoveConnection
{
    public function __construct(
        private ConnectionRepository $connections,
        private CredentialVault $credentials,
        private BindingRepository $bindings,
        private PendingBindingRepository $pendingBindings,
    ) {
    }

    /**
     * Number of bindings that have to be removed before the connection can be.
     */
    public function blockingBindings(Actor $actor, ConnectionId $connectionId): int
    {
        $this->ownedConnection($actor, $connectionId);

        return $this->bindings->countByConnection($connectionId);
    }

    public function remove(Actor $actor, ConnectionId $connectionId): void
    {
        $this->ownedConnection($actor, $connectionId);
        $bound = $this->bindings->countByConnection($connectionId);

        if ($bound > 0) {
            throw new InvalidArgumentException(sprintf(
                'The connection is still used by %d domain(s). Unbind them first.',
                $bound,
            ));
        }

        $this->pendingBindings->deleteForConnection($connectionId);
        $this->credentials->forget($connectionId);
        $this->connections->delete($connectionId);
    }

    private function ownedConnection(Actor $actor, ConnectionId $connectionId): void
    {
        if (!$actor->canAccessExtension()) {
            throw new InvalidArgumentException('The current account cannot manage DNS provider connections.');
        }

        $connection = $this->connections->find($connectionId);

        // Another account's connection is reported exactly like a missing one.
        if ($connection === null || !$connection->ownerClientId->equals($actor->clientId)) {
            throw new InvalidArgumentException('The provider connection was not found.');
        }
    }
}
