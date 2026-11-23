<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\Secret;

interface CredentialVault
{
    public function store(ConnectionId $connectionId, Secret $secret): void;

    public function reveal(ConnectionId $connectionId): Secret;

    public function has(ConnectionId $connectionId): bool;

    public function forget(ConnectionId $connectionId): void;
}
