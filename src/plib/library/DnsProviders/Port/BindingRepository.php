<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\BindingCollection;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\ZoneName;

interface BindingRepository
{
    public function save(DomainBinding $binding): DomainBinding;

    /**
     * Writes only the status, the last error, and the last synchronization
     * time of a saved binding, so that settings changed meanwhile by another
     * request are kept.
     */
    public function saveStatus(DomainBinding $binding): void;

    public function findByDomainId(DomainId $domainId): ?DomainBinding;

    public function findByZoneName(ZoneName $zoneName): ?DomainBinding;

    public function listByManagedBy(ClientId $clientId): BindingCollection;

    /**
     * @param list<BindingStatus> $statuses
     */
    public function listByStatuses(array $statuses, int $limit = 20): BindingCollection;

    public function listByConnection(ConnectionId $connectionId): BindingCollection;

    public function countByConnection(ConnectionId $connectionId): int;

    public function delete(DomainBinding $binding): void;
}
