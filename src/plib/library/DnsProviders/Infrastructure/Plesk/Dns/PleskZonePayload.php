<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\UnsupportedRecord;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;
use PleskExt\DnsProviders\Domain\ZoneName;

final readonly class PleskZonePayload
{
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
    public static function fromArray(array $payload, bool $proxyWebRecords = false): self
    {
        $name = ZoneName::fromString(PleskPayload::string($payload, 'name'));
        $displayName = PleskPayload::optionalString($payload, 'displayName', $name->value);
        $records = [];
        $unsupported = [];
        $seen = [];

        foreach (PleskPayload::array($payload, 'rr') as $rawRecord) {
            if (!is_array($rawRecord)) {
                continue;
            }

            try {
                $record = (new PleskRecordMapper())->toDomain(PleskRecordPayload::fromArray($rawRecord), $proxyWebRecords);
            } catch (InvalidArgumentException $exception) {
                $unsupported[] = new UnsupportedRecord(
                    self::recordName($rawRecord),
                    self::recordType($rawRecord),
                    $exception->getMessage(),
                );
                continue;
            }

            $identity = $record->identityKey();

            if (array_key_exists($identity, $seen)) {
                $unsupported[] = new UnsupportedRecord(
                    $record->name,
                    $record->type()->value,
                    'Duplicate record in the Plesk zone.',
                );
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
