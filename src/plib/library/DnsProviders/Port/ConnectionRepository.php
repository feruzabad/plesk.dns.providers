<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionCollection;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ProviderConnection;

interface ConnectionRepository
{
    public function save(ProviderConnection $connection): void;

    public function find(ConnectionId $id): ?ProviderConnection;

    public function listOwnedBy(ClientId $owner): ConnectionCollection;

    /**
     * Every connection of every owner. For maintenance only, never for a UI.
     */
    public function listAll(): ConnectionCollection;

    public function delete(ConnectionId $id): void;
}
