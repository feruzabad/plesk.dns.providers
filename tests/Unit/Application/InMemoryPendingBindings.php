<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\PendingBinding;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\PendingBindingRepository;

final class InMemoryPendingBindings implements PendingBindingRepository
{
    /** @var array<int, array{pending: PendingBinding, consumed: bool}> */
    private array $rows = [];
    private int $nextId = 1;

    public function add(ClientId $managedBy, ConnectionId $connectionId, ZoneName $zoneName): void
    {
        $this->deleteForZone($zoneName);
        $id = $this->nextId++;
        $this->rows[$id] = [
            'pending' => new PendingBinding($id, $managedBy, $connectionId, $zoneName, new DateTimeImmutable()),
            'consumed' => false,
        ];
    }

    public function consume(ClientId $managedBy, ZoneName $zoneName, DateTimeImmutable $notBefore): ?PendingBinding
    {
        foreach ($this->rows as $id => $row) {
            $pending = $row['pending'];

            if (
                $row['consumed']
                || !$pending->managedByClientId->equals($managedBy)
                || !$pending->zoneName->equals($zoneName)
                || $pending->createdAt < $notBefore
            ) {
                continue;
            }

            $this->rows[$id]['consumed'] = true;

            return $pending;
        }

        return null;
    }

    public function markFailed(PendingBinding $pending, string $error): void
    {
        $this->rows[$pending->id] = [
            'pending' => new PendingBinding(
                $pending->id,
                $pending->managedByClientId,
                $pending->connectionId,
                $pending->zoneName,
                $pending->createdAt,
                new DateTimeImmutable(),
                $error,
            ),
            'consumed' => true,
        ];
    }

    public function listFailed(ClientId $managedBy): array
    {
        $failed = [];

        foreach (array_reverse($this->rows) as $row) {
            if ($row['pending']->hasFailed() && $row['pending']->managedByClientId->equals($managedBy)) {
                $failed[] = $row['pending'];
            }
        }

        return $failed;
    }

    public function deleteForZone(ZoneName $zoneName): void
    {
        $this->rows = array_filter(
            $this->rows,
            static fn (array $row): bool => !$row['pending']->zoneName->equals($zoneName),
        );
    }

    public function deleteForConnection(ConnectionId $connectionId): void
    {
        $this->rows = array_filter(
            $this->rows,
            static fn (array $row): bool => !$row['pending']->connectionId->equals($connectionId),
        );
    }

    public function purge(DateTimeImmutable $unusedBefore, DateTimeImmutable $failedBefore): void
    {
    }

    public function openCount(): int
    {
        return count(array_filter($this->rows, static fn (array $row): bool => !$row['consumed']));
    }
}
