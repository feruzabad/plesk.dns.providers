<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\UnsupportedRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;
use PleskExt\DnsProviders\Domain\ZoneName;

final readonly class PleskZonePayload
{
    /**
     * Rows Plesk keeps with a zone's records that are not DNS records: the
     * transfer restrictions (AXFR) and the primary servers of a secondary
     * zone (master).
     */
    private const PANEL_ENTRIES = ['AXFR', 'MASTER', 'NONE'];

    /**
     * @param UnsupportedRecordCollection $unsupported records of the zone that
     *                                                 cannot be represented
     */
    public function __construct(
        public ZoneName $name,
        public string $displayName,
        public RecordSet $records,
        public UnsupportedRecordCollection $unsupported,
    ) {
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromArray(array $payload, ?ProxyPolicy $proxy = null): self
    {
        $name = ZoneName::fromString(PleskPayload::string($payload, 'name'));
        $displayName = PleskPayload::optionalString($payload, 'displayName', $name->value);
        $records = [];
        $unsupported = [];
        $seen = [];
        $rawRecords = PleskPayload::array($payload, 'rr');
        $proxy = ($proxy ?? new ProxyPolicy())->protecting(...self::serviceHosts($rawRecords));

        foreach ($rawRecords as $rawRecord) {
            if (
                !is_array($rawRecord)
                || in_array(strtoupper(self::recordType($rawRecord)), self::PANEL_ENTRIES, true)
                || self::isReverseRecord($rawRecord)
            ) {
                continue;
            }

            try {
                $record = (new PleskRecordMapper())->toDomain(PleskRecordPayload::fromArray($rawRecord), $proxy);
            } catch (InvalidArgumentException $exception) {
                $unsupported[] = new UnsupportedRecord(
                    self::recordName($rawRecord),
                    self::recordType($rawRecord),
                    $exception->getMessage(),
                );
                continue;
            }

            $identity = $record->identityKey();

            // Two spellings of one record (a target with and without the
            // trailing dot, for example) are one record to the provider.
            if (array_key_exists($identity, $seen)) {
                continue;
            }

            $seen[$identity] = true;
            $records[] = $record;
        }

        return new self(
            $name,
            $displayName,
            RecordSet::fromIterable($records),
            new UnsupportedRecordCollection(...$unsupported),
        );
    }

    /**
     * Host names that mail delivery, delegation, or a service record points
     * to. Proxying their address records would break that service.
     *
     * @param array<array-key, mixed> $rawRecords
     * @return list<string>
     */
    private static function serviceHosts(array $rawRecords): array
    {
        $hosts = [];

        foreach ($rawRecords as $rawRecord) {
            if (!is_array($rawRecord)) {
                continue;
            }

            $type = $rawRecord['type'] ?? null;
            $value = $rawRecord['value'] ?? null;

            if (is_string($type) && is_string($value) && in_array(strtoupper($type), ['MX', 'NS', 'SRV'], true)) {
                $hosts[] = $value;
            }
        }

        return $hosts;
    }

    /**
     * A reverse record of one of the domain's addresses. Plesk keeps it with
     * the zone's records as a PTR row named after the address, with the mask
     * in "opt", and hands it to the backend separately (createPTRs and
     * deletePTRs). It belongs to a reverse zone, not to this one.
     *
     * @param array<array-key, mixed> $payload
     */
    private static function isReverseRecord(array $payload): bool
    {
        $host = $payload['host'] ?? null;

        return strtoupper(self::recordType($payload)) === 'PTR'
            && is_string($host)
            && filter_var(rtrim($host, '.'), FILTER_VALIDATE_IP) !== false;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private static function recordName(array $payload): RecordName
    {
        $host = $payload['host'] ?? null;

        if (!is_string($host)) {
            return RecordName::fromString('invalid.invalid');
        }

        try {
            return RecordName::fromString($host);
        } catch (InvalidArgumentException) {
            return RecordName::fromString('invalid.invalid');
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private static function recordType(array $payload): string
    {
        $type = $payload['type'] ?? null;

        return is_string($type) ? $type : 'UNKNOWN';
    }
}
