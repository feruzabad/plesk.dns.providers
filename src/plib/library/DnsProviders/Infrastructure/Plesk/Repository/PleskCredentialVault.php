<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use InvalidArgumentException;
use pm_Crypt;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Port\CredentialVault;
use Zend_Db_Adapter_Abstract;

final class PleskCredentialVault implements CredentialVault
{
    private const TABLE = 'dns_providers_credentials';

    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function store(ConnectionId $connectionId, Secret $secret): void
    {
        $this->db->query(
            'REPLACE INTO ' . self::TABLE . ' (connection_id, ciphertext, updated_at) VALUES (?, ?, ?)',
            [$connectionId->value, pm_Crypt::encrypt($secret->reveal()), date('Y-m-d H:i:s')],
        );
    }

    public function reveal(ConnectionId $connectionId): Secret
    {
        $row = $this->db->fetchRow(
            'SELECT ciphertext FROM ' . self::TABLE . ' WHERE connection_id = ?',
            [$connectionId->value],
        );

        if (!is_array($row)) {
            throw new InvalidArgumentException(sprintf('Credentials for connection "%s" were not found.', $connectionId->value));
        }

        return Secret::fromString(pm_Crypt::decrypt(PleskRow::string($row, 'ciphertext')));
    }

    public function has(ConnectionId $connectionId): bool
    {
        $count = $this->db->fetchOne(
            'SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE connection_id = ?',
            [$connectionId->value],
        );

        return (int) $count > 0;
    }

    public function forget(ConnectionId $connectionId): void
    {
        $this->db->delete(self::TABLE, ['connection_id = ?' => $connectionId->value]);
    }
}
