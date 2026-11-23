<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Record;

/**
 * Finds the panel record that is a given record, compared the way the
 * extension compares records. Plesk's own spelling of a value does not
 * matter then: the letter case of TLSA or DS data, or a TXT value that the
 * `dns` utility cannot find.
 */
final class PleskRecordLookup
{
    /**
     * @param iterable<int, PleskRecordPayload> $candidates panel records by ID
     * @return int|null the ID, or null when no record or more than one matches
     */
    public static function find(Record $record, iterable $candidates): ?int
    {
        $mapper = new PleskRecordMapper();
        $identity = $record->identityKey();
        $match = null;

        foreach ($candidates as $id => $candidate) {
            try {
                $mapped = $mapper->toDomain($candidate);
            } catch (InvalidArgumentException) {
                continue;
            }

            if ($mapped->identityKey() !== $identity) {
                continue;
            }

            if ($match !== null) {
                // Two records are the same record: do not guess.
                return null;
            }

            $match = $id;
        }

        return $match;
    }
}
