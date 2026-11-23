<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\BindingCollection;
use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\BindingRepository;

/**
 * Stores bindings like the database: a full save replaces the row, a status
 * save changes only the status columns.
 */
final class InMemoryBindings implements BindingRepository
{
    /** @var array<int, DomainBinding> */
    public array $rows = [];

    /** @var list<int> ids in the order of their last change, oldest first */
    private array $changeOrder = [];

    /** @var array<int, true> ids with an open request for one more synchronization */
    public array $resyncRequested = [];

    public int $fullSaves = 0;

    public function save(DomainBinding $binding): DomainBinding
    {
        $this->fullSaves++;
        $binding = $binding->id === null
            ? $binding->withId(BindingId::fromInt(count($this->rows) + 1))
            : $binding;
        $this->store($binding);

        return $binding;
    }

    public function saveStatus(DomainBinding $binding): void
    {
        $id = $binding->id?->value;

        if ($id === null || !array_key_exists($id, $this->rows)) {
            return;
        }

        $this->store($this->rows[$id]->withStatus($binding->status, $binding->lastError, $binding->lastSyncedAt));
    }

    public function findByDomainId(DomainId $domainId): ?DomainBinding
    {
        foreach ($this->rows as $binding) {
            if ($binding->domainId->value === $domainId->value) {
                return $binding;
            }
        }

        return null;
    }

    public function findByZoneName(ZoneName $zoneName): ?DomainBinding
    {
        foreach ($this->rows as $binding) {
            if ($binding->zoneName->equals($zoneName)) {
                return $binding;
            }
        }

        return null;
    }

    public function listByManagedBy(ClientId $clientId): BindingCollection
    {
        return new BindingCollection(...array_values(array_filter(
            $this->rows,
            static fn (DomainBinding $binding): bool => $binding->managedByClientId->equals($clientId),
        )));
    }

    public function requestResync(DomainBinding $binding): void
    {
        if ($binding->id !== null) {
            $this->resyncRequested[$binding->id->value] = true;
        }
    }

    public function takeResyncRequest(DomainBinding $binding): bool
    {
        $id = $binding->id?->value;

        if ($id === null || !array_key_exists($id, $this->resyncRequested)) {
            return false;
        }

        unset($this->resyncRequested[$id]);

        return true;
    }

    public function listForRetry(DateTimeImmutable $activationCheckBefore, int $limit = 20): BindingCollection
    {
        $found = [];

        foreach ($this->changeOrder as $id) {
            $binding = $this->rows[$id];
            $waitsForSync = $binding->status === BindingStatus::Pending
                && ($binding->lastError !== null || $binding->lastSyncedAt === null || $binding->lastSyncedAt < $activationCheckBefore);

            if (
                $binding->status === BindingStatus::Error
                || $waitsForSync
                || array_key_exists($id, $this->resyncRequested)
            ) {
                $found[] = $binding;
            }
        }

        return new BindingCollection(...array_slice($found, 0, $limit));
    }

    public function listByConnection(ConnectionId $connectionId): BindingCollection
    {
        return new BindingCollection(...array_values(array_filter(
            $this->rows,
            static fn (DomainBinding $binding): bool => $binding->connectionId->value === $connectionId->value,
        )));
    }

    public function countByConnection(ConnectionId $connectionId): int
    {
        return count($this->listByConnection($connectionId));
    }

    public function delete(DomainBinding $binding): void
    {
        $id = $binding->id?->value;

        if ($id !== null) {
            unset($this->rows[$id]);
            $this->changeOrder = array_values(array_diff($this->changeOrder, [$id]));
        }
    }

    public function status(int $id): BindingStatus
    {
        return $this->rows[$id]->status;
    }

    private function store(DomainBinding $binding): void
    {
        $id = $binding->id->value ?? 0;
        $this->rows[$id] = $binding;
        $this->changeOrder = [...array_values(array_diff($this->changeOrder, [$id])), $id];
    }
}
