<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use PleskExt\DnsProviders\Domain\ClientHierarchy;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ClientNode;
use PleskExt\DnsProviders\Domain\ClientType;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use Zend_Db_Adapter_Abstract;

final class PleskClientRepository implements ClientHierarchyRepository
{
    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function load(): ClientHierarchy
    {
        $rows = $this->db->fetchAll('SELECT id, type, parent_id FROM clients');
        $nodes = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $parentId = PleskRow::int($row, 'parent_id');
            $nodes[] = new ClientNode(
                ClientId::fromInt(PleskRow::int($row, 'id')),
                ClientType::from(PleskRow::string($row, 'type')),
                $parentId === 0 ? null : ClientId::fromInt($parentId),
            );
        }

        return new ClientHierarchy(...$nodes);
    }
}
