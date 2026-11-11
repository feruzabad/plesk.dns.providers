<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionCollection;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ConnectionStatus;
use PleskExt\DnsProviders\Domain\ProviderAccountId;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use Zend_Db_Adapter_Abstract;

final class PleskConnectionRepository implements ConnectionRepository
{
    private const TABLE = 'dns_providers_connections';

    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function save(ProviderConnection $connection): void
    {
        $now = date('Y-m-d H:i:s');
        $data = [
            'id' => $connection->id->value,
            'provider_id' => $connection->providerId->value,
            'owner_client_id' => $connection->ownerClientId->value,
            'label' => $connection->label,
            'external_account_id' => $connection->externalAccountId?->value,
            'status' => $connection->status->value,
            'updated_at' => $now,
        ];

        $exists = $this->db->fetchOne(
            'SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE id = ?',
            [$connection->id->value],
        );

        if ((int) $exists > 0) {
            $this->db->update(self::TABLE, $data, ['id = ?' => $connection->id->value]);

            return;
        }

        $this->db->insert(self::TABLE, $data + ['created_at' => $now]);
    }

    public function find(ConnectionId $id): ?ProviderConnection
    {
        $row = $this->db->fetchRow(
            'SELECT * FROM ' . self::TABLE . ' WHERE id = ?',
            [$id->value],
        );

        return is_array($row) ? $this->map($row) : null;
    }

    public function listOwnedBy(ClientId $owner): ConnectionCollection
    {
        return $this->collect($this->db->fetchAll(
            'SELECT * FROM ' . self::TABLE . ' WHERE owner_client_id = ? ORDER BY label',
            [$owner->value],
        ));
    }

    public function listAll(): ConnectionCollection
    {
        return $this->collect($this->db->fetchAll('SELECT * FROM ' . self::TABLE . ' ORDER BY created_at'));
    }

    public function delete(ConnectionId $id): void
    {
        $this->db->delete(self::TABLE, ['id = ?' => $id->value]);
    }

    /**
     * @param array<array-key, mixed> $rows
     */
    private function collect(array $rows): ConnectionCollection
    {
        $connections = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $connections[] = $this->map($row);
            }
        }

        return new ConnectionCollection(...$connections);
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function map(array $row): ProviderConnection
    {
        $accountId = PleskRow::nullableString($row, 'external_account_id');

        return new ProviderConnection(
            ConnectionId::fromString(PleskRow::string($row, 'id')),
            ProviderId::fromString(PleskRow::string($row, 'provider_id')),
            ClientId::fromInt(PleskRow::int($row, 'owner_client_id')),
            PleskRow::string($row, 'label'),
            $accountId === null || $accountId === '' ? null : ProviderAccountId::fromString($accountId),
            ConnectionStatus::from(PleskRow::string($row, 'status')),
        );
    }
}
