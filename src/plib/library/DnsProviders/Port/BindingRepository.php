<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\BindingCollection;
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
     * Asks for one more synchronization of the binding: a change arrived
     * while another synchronization of its zone was running.
     */
    public function requestResync(DomainBinding $binding): void;

    /**
     * Clears an open request for one more synchronization.
     *
     * @return bool whether a request was open
     */
    public function takeResyncRequest(DomainBinding $binding): bool;

    /**
     * Bindings for the scheduled retry, least recently changed first: in
     * error, with an open request for one more synchronization, or pending
     * with a change waiting or without a successful synchronization yet.
     *
     * A pending binding whose last synchronization succeeded only waits for
     * the provider to activate its zone. It is listed when that
     * synchronization happened before $activationCheckBefore.
     */
    public function listForRetry(DateTimeImmutable $activationCheckBefore, int $limit = 20): BindingCollection;

    public function listByConnection(ConnectionId $connectionId): BindingCollection;

    public function countByConnection(ConnectionId $connectionId): int;

    public function delete(DomainBinding $binding): void;
}
