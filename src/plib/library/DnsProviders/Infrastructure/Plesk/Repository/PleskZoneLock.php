<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\ZoneLock;
use Zend_Db_Adapter_Abstract;

final class PleskZoneLock implements ZoneLock
{
    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function acquire(ZoneName $zoneName): bool
    {
        $result = $this->db->fetchOne('SELECT GET_LOCK(?, 10)', [$this->lockName($zoneName)]);

        return (int) $result === 1;
    }

    public function release(ZoneName $zoneName): void
    {
        $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$this->lockName($zoneName)]);
    }

    private function lockName(ZoneName $zoneName): string
    {
        return 'dns_providers_' . substr(sha1($zoneName->value), 0, 32);
    }
}
