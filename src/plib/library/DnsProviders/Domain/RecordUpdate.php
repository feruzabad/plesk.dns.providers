<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

/**
 * A provider record that a synchronization writes over with a desired record.
 */
final readonly class RecordUpdate
{
    /**
     * @param bool $formatOnly whether only the provider's stored notation
     *                         changes, not the record's value
     */
    public function __construct(
        public Record $current,
        public Record $desired,
        public bool $formatOnly = false,
    ) {
    }
}
