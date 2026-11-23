<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\BindingCollection;
use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Domain\BindingMode;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\ProviderZoneId;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Port\BindingRepository;
use Zend_Db_Adapter_Abstract;

final class PleskBindingRepository implements BindingRepository
{
    private const TABLE = 'dns_providers_bindings';

    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function save(DomainBinding $binding): DomainBinding
    {
        $now = date('Y-m-d H:i:s');
        $data = [
            'domain_id' => $binding->domainId->value,
            'connection_id' => $binding->connectionId->value,
            'provider_zone_id' => $binding->providerZoneId->value,
            'zone_name' => $binding->zoneName->value,
            'mode' => $binding->mode->value,
            'status' => $binding->status->value,
            'managed_by_client_id' => $binding->managedByClientId->value,
            'domain_owner_client_id' => $binding->domainOwnerClientId->value,
            'auto_sync' => $binding->autoSync ? 1 : 0,
            'proxy_web_records' => $binding->proxyWebRecords ? 1 : 0,
            'last_error' => $binding->lastError,
            'last_synced_at' => $binding->lastSyncedAt?->format('Y-m-d H:i:s'),
            'updated_at' => $now,
        ];

        if ($binding->id === null) {
            $this->db->insert(self::TABLE, $data + ['created_at' => $now]);

            return $binding->withId(BindingId::fromInt((int) $this->db->lastInsertId()));
        }

        $this->db->update(self::TABLE, $data, ['id = ?' => $binding->id->value]);

        return $binding;
    }

    public function saveStatus(DomainBinding $binding): void
    {
        if ($binding->id === null) {
            $this->save($binding);

            return;
        }

        $this->db->update(self::TABLE, [
            'status' => $binding->status->value,
            'last_error' => $binding->lastError,
            'last_synced_at' => $binding->lastSyncedAt?->format('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ], ['id = ?' => $binding->id->value]);
    }

    public function findByDomainId(DomainId $domainId): ?DomainBinding
    {
        $row = $this->db->fetchRow(
            'SELECT * FROM ' . self::TABLE . ' WHERE domain_id = ?',
            [$domainId->value],
        );

        return is_array($row) ? $this->map($row) : null;
    }

    public function findByZoneName(ZoneName $zoneName): ?DomainBinding
    {
        $row = $this->db->fetchRow(
            'SELECT * FROM ' . self::TABLE . ' WHERE zone_name = ? ORDER BY id DESC LIMIT 1',
            [$zoneName->value],
        );

        return is_array($row) ? $this->map($row) : null;
    }

    public function listByManagedBy(ClientId $clientId): BindingCollection
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM ' . self::TABLE . ' WHERE managed_by_client_id = ? ORDER BY id',
            [$clientId->value],
        );
        $bindings = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $bindings[] = $this->map($row);
            }
        }

        return new BindingCollection(...$bindings);
    }

    public function requestResync(DomainBinding $binding): void
    {
        if ($binding->id === null) {
            return;
        }

        $this->db->update(self::TABLE, ['resync_requested' => 1], ['id = ?' => $binding->id->value]);
    }

    public function takeResyncRequest(DomainBinding $binding): bool
    {
        if ($binding->id === null) {
            return false;
        }

        $cleared = $this->db->update(
            self::TABLE,
            ['resync_requested' => 0],
            ['id = ?' => $binding->id->value, 'resync_requested = ?' => 1],
        );

        return $cleared > 0;
    }

    public function listForRetry(DateTimeImmutable $activationCheckBefore, int $limit = 20): BindingCollection
    {
        $limit = max(1, min($limit, 100));
        $rows = $this->db->fetchAll(
            'SELECT * FROM ' . self::TABLE
            . ' WHERE status = ? OR resync_requested = 1'
            . ' OR (status = ? AND (last_error IS NOT NULL OR last_synced_at IS NULL OR last_synced_at < ?))'
            . ' ORDER BY updated_at ASC LIMIT ' . $limit,
            [
                BindingStatus::Error->value,
                BindingStatus::Pending->value,
                $activationCheckBefore->format('Y-m-d H:i:s'),
            ],
        );
        $bindings = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $bindings[] = $this->map($row);
            }
        }

        return new BindingCollection(...$bindings);
    }

    public function listByConnection(ConnectionId $connectionId): BindingCollection
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM ' . self::TABLE . ' WHERE connection_id = ? ORDER BY id',
            [$connectionId->value],
        );
        $bindings = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $bindings[] = $this->map($row);
            }
        }

        return new BindingCollection(...$bindings);
    }

    public function countByConnection(ConnectionId $connectionId): int
    {
        $count = $this->db->fetchOne(
            'SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE connection_id = ?',
            [$connectionId->value],
        );

        return (int) $count;
    }

    public function delete(DomainBinding $binding): void
    {
        if ($binding->id !== null) {
            // The proxy choices belong to the binding and go with it.
            $this->db->delete('dns_providers_record_proxy', ['binding_id = ?' => $binding->id->value]);
            $this->db->delete(self::TABLE, ['id = ?' => $binding->id->value]);
        }
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function map(array $row): DomainBinding
    {
        $lastSyncedAt = PleskRow::nullableString($row, 'last_synced_at');

        return new DomainBinding(
            BindingId::fromInt(PleskRow::int($row, 'id')),
            DomainId::fromInt(PleskRow::int($row, 'domain_id')),
            ConnectionId::fromString(PleskRow::string($row, 'connection_id')),
            ProviderZoneId::fromString(PleskRow::string($row, 'provider_zone_id')),
            ZoneName::fromString(PleskRow::string($row, 'zone_name')),
            BindingMode::from(PleskRow::string($row, 'mode')),
            BindingStatus::from(PleskRow::string($row, 'status')),
            ClientId::fromInt(PleskRow::int($row, 'managed_by_client_id')),
            ClientId::fromInt(PleskRow::int($row, 'domain_owner_client_id')),
            PleskRow::int($row, 'auto_sync') === 1,
            PleskRow::int($row, 'proxy_web_records') === 1,
            PleskRow::nullableString($row, 'last_error'),
            $lastSyncedAt === null ? null : new DateTimeImmutable($lastSyncedAt),
        );
    }
}
