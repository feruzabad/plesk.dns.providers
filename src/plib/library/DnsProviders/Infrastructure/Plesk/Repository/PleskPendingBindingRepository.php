<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\PendingBinding;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Port\PendingBindingRepository;
use Zend_Db_Adapter_Abstract;

final class PleskPendingBindingRepository implements PendingBindingRepository
{
    private const TABLE = 'dns_providers_pending_bindings';
    private const COLUMNS = 'id, managed_by_client_id, connection_id, zone_name, created_at, failed_at, error';
    private const DATE_FORMAT = 'Y-m-d H:i:s';
    private const MAX_ERROR_LENGTH = 1000;

    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function add(ClientId $managedBy, ConnectionId $connectionId, ZoneName $zoneName): void
    {
        $this->deleteForZone($zoneName);
        $this->db->insert(self::TABLE, [
            'managed_by_client_id' => $managedBy->value,
            'connection_id' => $connectionId->value,
            'zone_name' => $zoneName->value,
            'created_at' => date(self::DATE_FORMAT),
        ]);
    }

    public function consume(ClientId $managedBy, ZoneName $zoneName, DateTimeImmutable $notBefore): ?PendingBinding
    {
        $row = $this->db->fetchRow(
            'SELECT ' . self::COLUMNS . '
             FROM ' . self::TABLE . '
             WHERE managed_by_client_id = ? AND zone_name = ?
               AND consumed_at IS NULL AND failed_at IS NULL AND created_at >= ?
             ORDER BY id ASC LIMIT 1',
            [$managedBy->value, $zoneName->value, $notBefore->format(self::DATE_FORMAT)],
        );

        if (!is_array($row)) {
            return null;
        }

        $updated = $this->db->query(
            'UPDATE ' . self::TABLE . ' SET consumed_at = ? WHERE id = ? AND consumed_at IS NULL',
            [date(self::DATE_FORMAT), PleskRow::int($row, 'id')],
        )->rowCount();

        if ($updated === 0) {
            return $this->consume($managedBy, $zoneName, $notBefore);
        }

        return $this->hydrate($row);
    }

    public function markFailed(PendingBinding $pending, string $error): void
    {
        $now = date(self::DATE_FORMAT);

        $this->db->update(
            self::TABLE,
            [
                'consumed_at' => $now,
                'failed_at' => $now,
                'error' => mb_substr($error, 0, self::MAX_ERROR_LENGTH),
            ],
            ['id = ?' => $pending->id],
        );
    }

    public function listFailed(ClientId $managedBy): array
    {
        $rows = $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . '
             FROM ' . self::TABLE . '
             WHERE managed_by_client_id = ? AND zone_name IS NOT NULL AND failed_at IS NOT NULL
             ORDER BY id DESC',
            [$managedBy->value],
        );
        $failed = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $failed[] = $this->hydrate($row);
            }
        }

        return $failed;
    }

    public function deleteForZone(ZoneName $zoneName): void
    {
        $this->db->delete(self::TABLE, ['zone_name = ?' => $zoneName->value]);
    }

    public function deleteForConnection(ConnectionId $connectionId): void
    {
        $this->db->delete(self::TABLE, ['connection_id = ?' => $connectionId->value]);
    }

    public function purge(DateTimeImmutable $unusedBefore, DateTimeImmutable $failedBefore): void
    {
        $this->db->query(
            'DELETE FROM ' . self::TABLE . '
             WHERE zone_name IS NULL
                OR (failed_at IS NULL AND created_at < ?)
                OR failed_at < ?',
            [$unusedBefore->format(self::DATE_FORMAT), $failedBefore->format(self::DATE_FORMAT)],
        );
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function hydrate(array $row): PendingBinding
    {
        $failedAt = PleskRow::nullableString($row, 'failed_at');

        return new PendingBinding(
            PleskRow::int($row, 'id'),
            ClientId::fromInt(PleskRow::int($row, 'managed_by_client_id')),
            ConnectionId::fromString(PleskRow::string($row, 'connection_id')),
            ZoneName::fromString(PleskRow::string($row, 'zone_name')),
            new DateTimeImmutable(PleskRow::string($row, 'created_at')),
            $failedAt === null ? null : new DateTimeImmutable($failedAt),
            PleskRow::nullableString($row, 'error'),
        );
    }
}
