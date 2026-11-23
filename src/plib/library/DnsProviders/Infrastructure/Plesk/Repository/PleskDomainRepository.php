<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\ClientHierarchy;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\PleskDomain;
use PleskExt\DnsProviders\Domain\PleskDomainCollection;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Port\DomainRepository;
use Zend_Db_Adapter_Abstract;

final class PleskDomainRepository implements DomainRepository
{
    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
        private readonly PleskClientRepository $clients,
    ) {
    }

    public function find(DomainId $id): ?PleskDomain
    {
        $row = $this->db->fetchRow(
            <<<'SQL'
SELECT d.id, d.name, d.cl_id, z.status AS dns_status, z.type AS dns_type
FROM domains d
LEFT JOIN dns_zone z ON z.name = d.name
WHERE d.id = ?
SQL,
            [$id->value],
        );

        if (!is_array($row)) {
            return null;
        }

        return $this->map($row, $this->clients->load());
    }

    public function findByZoneName(ZoneName $name): ?PleskDomain
    {
        $row = $this->db->fetchRow(
            <<<'SQL'
SELECT d.id, d.name, d.cl_id, z.status AS dns_status, z.type AS dns_type
FROM domains d
LEFT JOIN dns_zone z ON z.name = d.name
WHERE d.name = ?
SQL,
            [$name->value],
        );

        if (!is_array($row)) {
            return null;
        }

        return $this->map($row, $this->clients->load());
    }

    public function listHostedBy(ClientId $clientId): PleskDomainCollection
    {
        $rows = $this->db->fetchAll(
            <<<'SQL'
SELECT d.id, d.name, d.cl_id, z.status AS dns_status, z.type AS dns_type
FROM domains d
LEFT JOIN dns_zone z ON z.name = d.name
ORDER BY d.name
SQL,
        );

        $hierarchy = $this->clients->load();
        $domains = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            try {
                $domain = $this->map($row, $hierarchy);
            } catch (InvalidArgumentException) {
                continue;
            }

            if (!$domain->hostingProviderClientId->equals($clientId)) {
                continue;
            }

            $domains[] = $domain;
        }

        return new PleskDomainCollection(...$domains);
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function map(array $row, ClientHierarchy $hierarchy): PleskDomain
    {
        $owner = ClientId::fromInt(PleskRow::int($row, 'cl_id'));
        $dnsStatus = PleskRow::nullableInt($row, 'dns_status');
        // Plesk keeps the type of a secondary zone as "slave".
        $dnsType = PleskRow::nullableString($row, 'dns_type');

        return new PleskDomain(
            DomainId::fromInt(PleskRow::int($row, 'id')),
            ZoneName::fromString(PleskRow::string($row, 'name')),
            $owner,
            $hierarchy->hostingProvider($owner),
            $dnsStatus === 0,
            $dnsType === 'slave',
        );
    }
}
