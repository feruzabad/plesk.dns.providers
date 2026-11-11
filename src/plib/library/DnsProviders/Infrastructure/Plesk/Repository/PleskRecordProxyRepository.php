<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Port\RecordProxyRepository;
use Zend_Db_Adapter_Abstract;

final class PleskRecordProxyRepository implements RecordProxyRepository
{
    private const TABLE = 'dns_providers_record_proxy';

    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function choices(BindingId $bindingId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT record_name, proxied FROM ' . self::TABLE . ' WHERE binding_id = ?',
            [$bindingId->value],
        );
        $choices = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $choices[PleskRow::string($row, 'record_name')] = PleskRow::int($row, 'proxied') === 1;
            }
        }

        return $choices;
    }

    public function replace(BindingId $bindingId, array $choices): void
    {
        $this->db->delete(self::TABLE, ['binding_id = ?' => $bindingId->value]);

        foreach ($choices as $name => $proxied) {
            $this->db->insert(self::TABLE, [
                'binding_id' => $bindingId->value,
                'record_name' => strtolower($name),
                'proxied' => $proxied ? 1 : 0,
            ]);
        }
    }
}
