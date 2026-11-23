<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk;

use Throwable;
use Zend_Db_Adapter_Abstract;

/**
 * Creates and migrates the extension's tables.
 *
 * The statements work on MySQL and MariaDB: columns and indexes added after
 * a table was created are checked in information_schema first, because
 * MySQL has no ADD COLUMN IF NOT EXISTS. The installed version is stored in
 * its own table, so a normal request reads one row instead of running DDL.
 */
final readonly class DatabaseSchema
{
    /**
     * Raise it whenever a statement, column, or index is added.
     */
    public const VERSION = 1;

    private const VERSION_TABLE = 'dns_providers_schema';

    private const LOCK = 'dns_providers_schema';

    /**
     * Columns added after the first release of their table.
     *
     * @var list<array{string, string, string}> table, column, definition
     */
    private const COLUMNS = [
        ['dns_providers_bindings', 'proxy_web_records', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER auto_sync'],
        ['dns_providers_bindings', 'resync_requested', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER last_synced_at'],
        ['dns_providers_pending_bindings', 'zone_name', 'VARCHAR(255) NULL AFTER connection_id'],
        ['dns_providers_pending_bindings', 'failed_at', 'DATETIME NULL AFTER consumed_at'],
        ['dns_providers_pending_bindings', 'error', 'TEXT NULL AFTER failed_at'],
    ];

    /**
     * @var list<array{string, string, string}> table, index, columns
     */
    private const INDEXES = [
        ['dns_providers_pending_bindings', 'zone_name', 'zone_name'],
    ];

    private const TABLES = [
        'dns_providers_schema',
        'dns_providers_sync_runs',
        'dns_providers_record_proxy',
        'dns_providers_pending_bindings',
        'dns_providers_bindings',
        'dns_providers_credentials',
        'dns_providers_connections',
    ];

    public function __construct(
        private Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function ensure(): void
    {
        if ($this->installedVersion() >= self::VERSION) {
            return;
        }

        // Two requests may arrive at a fresh installation at once.
        $this->db->fetchOne('SELECT GET_LOCK(?, 30)', [self::LOCK]);

        try {
            if ($this->installedVersion() >= self::VERSION) {
                return;
            }

            $this->migrate();
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }
    }

    private function migrate(): void
    {
        foreach ($this->statements() as $statement) {
            $this->db->query($statement);
        }

        foreach (self::COLUMNS as [$table, $column, $definition]) {
            if (!$this->exists('COLUMNS', 'COLUMN_NAME', $table, $column)) {
                $this->db->query(sprintf('ALTER TABLE %s ADD COLUMN %s %s', $table, $column, $definition));
            }
        }

        foreach (self::INDEXES as [$table, $index, $columns]) {
            if (!$this->exists('STATISTICS', 'INDEX_NAME', $table, $index)) {
                $this->db->query(sprintf('ALTER TABLE %s ADD INDEX %s (%s)', $table, $index, $columns));
            }
        }

        $this->db->query('DELETE FROM ' . self::VERSION_TABLE);
        $this->db->insert(self::VERSION_TABLE, ['version' => self::VERSION]);
    }

    /**
     * @phpstan-impure another request may have migrated meanwhile
     */
    private function installedVersion(): int
    {
        // Before the first migration the table does not exist. Plesk writes
        // every failed query to its log as an error, so the table is looked
        // up first instead of reading it and catching the failure.
        if (!$this->exists('TABLES', 'TABLE_NAME', self::VERSION_TABLE, self::VERSION_TABLE)) {
            return 0;
        }

        try {
            $version = $this->db->fetchOne('SELECT MAX(version) FROM ' . self::VERSION_TABLE);
        } catch (Throwable) {
            return 0;
        }

        return is_numeric($version) ? (int) $version : 0;
    }

    /**
     * @param 'COLUMNS'|'STATISTICS'|'TABLES' $view
     */
    private function exists(string $view, string $nameColumn, string $table, string $name): bool
    {
        $count = $this->db->fetchOne(
            sprintf(
                'SELECT COUNT(*) FROM information_schema.%s WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND %s = ?',
                $view,
                $nameColumn,
            ),
            [$table, $name],
        );

        return is_numeric($count) && (int) $count > 0;
    }

    /**
     * Removes everything the extension stored, including the encrypted
     * credentials. Used when the extension is uninstalled.
     */
    public function drop(): void
    {
        foreach (self::TABLES as $table) {
            $this->db->query('DROP TABLE IF EXISTS ' . $table);
        }
    }

    /**
     * @return list<string>
     */
    private function statements(): array
    {
        return [
            <<<'SQL'
CREATE TABLE IF NOT EXISTS dns_providers_schema (
    version INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS dns_providers_connections (
    id VARCHAR(64) NOT NULL,
    provider_id VARCHAR(32) NOT NULL,
    owner_client_id INT UNSIGNED NOT NULL,
    label VARCHAR(255) NOT NULL,
    external_account_id VARCHAR(128) NULL,
    status VARCHAR(16) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY owner_client_id (owner_client_id),
    KEY provider_id (provider_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS dns_providers_credentials (
    connection_id VARCHAR(64) NOT NULL,
    ciphertext MEDIUMTEXT NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (connection_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS dns_providers_bindings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    domain_id INT UNSIGNED NOT NULL,
    connection_id VARCHAR(64) NOT NULL,
    provider_zone_id VARCHAR(128) NOT NULL,
    zone_name VARCHAR(255) NOT NULL,
    mode VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL,
    managed_by_client_id INT UNSIGNED NOT NULL,
    domain_owner_client_id INT UNSIGNED NOT NULL,
    auto_sync TINYINT(1) NOT NULL DEFAULT 1,
    proxy_web_records TINYINT(1) NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    last_synced_at DATETIME NULL,
    resync_requested TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY domain_id (domain_id),
    KEY connection_id (connection_id),
    KEY managed_by_client_id (managed_by_client_id),
    KEY status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS dns_providers_pending_bindings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    managed_by_client_id INT UNSIGNED NOT NULL,
    connection_id VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    consumed_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY managed_by_client_id (managed_by_client_id),
    KEY consumed_at (consumed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS dns_providers_sync_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    binding_id INT UNSIGNED NULL,
    domain_id INT UNSIGNED NOT NULL,
    trigger_type VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL,
    created_count INT UNSIGNED NOT NULL DEFAULT 0,
    updated_count INT UNSIGNED NOT NULL DEFAULT 0,
    deleted_count INT UNSIGNED NOT NULL DEFAULT 0,
    unchanged_count INT UNSIGNED NOT NULL DEFAULT 0,
    failure_count INT UNSIGNED NOT NULL DEFAULT 0,
    error TEXT NULL,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY binding_id (binding_id),
    KEY domain_id (domain_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS dns_providers_record_proxy (
    binding_id INT UNSIGNED NOT NULL,
    record_name VARCHAR(255) NOT NULL,
    proxied TINYINT(1) NOT NULL,
    PRIMARY KEY (binding_id, record_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        ];
    }
}
