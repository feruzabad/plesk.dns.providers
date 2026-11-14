<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\ApplyResult;
use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\SyncRun;
use PleskExt\DnsProviders\Domain\SyncRunCollection;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Port\SyncRunRepository;
use Zend_Db_Adapter_Abstract;

final class PleskSyncRunRepository implements SyncRunRepository
{
    private const TABLE = 'dns_providers_sync_runs';

    public function __construct(
        private readonly Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public function record(
        DomainId $domainId,
        ?BindingId $bindingId,
        string $trigger,
        string $status,
        ApplyResult $result,
        ?string $error,
    ): void {
        $now = date('Y-m-d H:i:s');

        $this->db->insert(self::TABLE, [
            'binding_id' => $bindingId?->value,
            'domain_id' => $domainId->value,
            'trigger_type' => $trigger,
            'status' => $status,
            'created_count' => $result->created,
            'updated_count' => $result->updated,
            'deleted_count' => $result->deleted,
            'unchanged_count' => $result->unchanged,
            'failure_count' => count($result->failures),
            'error' => $error,
            'started_at' => $now,
            'finished_at' => $now,
        ]);
    }

    public function prune(DateTimeImmutable $startedBefore, int $keepPerDomain): int
    {
        $keepPerDomain = max(1, $keepPerDomain);
        $deleted = $this->db->delete(self::TABLE, [
            'started_at < ?' => $startedBefore->format('Y-m-d H:i:s'),
        ]);
        $domainIds = $this->db->fetchCol(
            'SELECT domain_id FROM ' . self::TABLE . ' GROUP BY domain_id HAVING COUNT(*) > ?',
            [$keepPerDomain],
        );

        foreach ($domainIds as $domainId) {
            // The newest run that is no longer kept; it and older runs go.
            $cutoff = $this->db->fetchOne(
                'SELECT id FROM ' . self::TABLE . ' WHERE domain_id = ? ORDER BY id DESC LIMIT 1 OFFSET ' . $keepPerDomain,
                [$domainId],
            );

            if (is_numeric($cutoff)) {
                $deleted += $this->db->delete(self::TABLE, [
                    'domain_id = ?' => $domainId,
                    'id <= ?' => (int) $cutoff,
                ]);
            }
        }

        return $deleted;
    }

    public function listByDomain(DomainId $domainId, int $limit = 10): SyncRunCollection
    {
        $limit = max(1, min($limit, 50));
        $rows = $this->db->fetchAll(
            'SELECT * FROM ' . self::TABLE . ' WHERE domain_id = ? ORDER BY id DESC LIMIT ' . $limit,
            [$domainId->value],
        );
        $runs = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $runs[] = $this->map($row);
            }
        }

        return new SyncRunCollection(...$runs);
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function map(array $row): SyncRun
    {
        $bindingId = PleskRow::nullableInt($row, 'binding_id');
        $finishedAt = PleskRow::nullableString($row, 'finished_at');

        return new SyncRun(
            PleskRow::int($row, 'id'),
            $bindingId === null ? null : BindingId::fromInt($bindingId),
            DomainId::fromInt(PleskRow::int($row, 'domain_id')),
            PleskRow::string($row, 'trigger_type'),
            PleskRow::string($row, 'status'),
            PleskRow::int($row, 'created_count'),
            PleskRow::int($row, 'updated_count'),
            PleskRow::int($row, 'deleted_count'),
            PleskRow::int($row, 'unchanged_count'),
            PleskRow::int($row, 'failure_count'),
            PleskRow::nullableString($row, 'error'),
            new DateTimeImmutable(PleskRow::string($row, 'started_at')),
            $finishedAt === null ? null : new DateTimeImmutable($finishedAt),
        );
    }
}
