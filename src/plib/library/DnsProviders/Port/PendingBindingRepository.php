<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\PendingBinding;
use PleskExt\DnsProviders\Domain\ZoneName;

interface PendingBindingRepository
{
    /**
     * Stores the choice for a zone, replacing any earlier choice or failure
     * recorded for the same zone.
     */
    public function add(ClientId $managedBy, ConnectionId $connectionId, ZoneName $zoneName): void;

    /**
     * Claims the open choice for exactly this zone and hosting provider. A
     * claimed choice is never returned again.
     */
    public function consume(ClientId $managedBy, ZoneName $zoneName, DateTimeImmutable $notBefore): ?PendingBinding;

    public function markFailed(PendingBinding $pending, string $error): void;

    /**
     * @return list<PendingBinding> newest first
     */
    public function listFailed(ClientId $managedBy): array;

    public function deleteForZone(ZoneName $zoneName): void;

    public function deleteForConnection(ConnectionId $connectionId): void;

    /**
     * Removes choices that were never used and failures nobody acted on.
     */
    public function purge(DateTimeImmutable $unusedBefore, DateTimeImmutable $failedBefore): void;
}
