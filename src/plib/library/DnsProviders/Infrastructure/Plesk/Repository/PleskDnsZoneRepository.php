<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Zone;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskZonePayload;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use Zend_Db_Adapter_Abstract;

final class PleskDnsZoneRepository implements DnsZoneRepository
{
    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function load(ZoneName $name, ?ProxyPolicy $proxy = null): Zone
    {
        $zone = $this->db->fetchRow(
            'SELECT id, name, displayName FROM dns_zone WHERE name = ?',
            [$name->value],
        );

        if (!is_array($zone)) {
            throw new InvalidArgumentException(sprintf('Plesk DNS zone "%s" was not found.', $name->value));
        }

        $rows = $this->db->fetchAll(
            'SELECT host, displayHost, type, displayVal, opt, val, ttl FROM dns_recs WHERE dns_zone_id = ? ORDER BY id',
            [PleskRow::int($zone, 'id')],
        );
        $records = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $records[] = [
                'host' => PleskRow::string($row, 'host'),
                'displayHost' => PleskRow::string($row, 'displayHost'),
                'type' => PleskRow::string($row, 'type'),
                'displayValue' => PleskRow::string($row, 'displayVal'),
                'opt' => PleskRow::string($row, 'opt'),
                'value' => PleskRow::string($row, 'val'),
                'ttl' => PleskRow::nullableInt($row, 'ttl'),
            ];
        }

        $payload = PleskZonePayload::fromArray([
            'name' => PleskRow::string($zone, 'name'),
            'displayName' => PleskRow::nullableString($zone, 'displayName') ?? PleskRow::string($zone, 'name'),
            'rr' => $records,
        ], $proxy);

        return new Zone($payload->name, $payload->records, $payload->unsupported);
    }
}
