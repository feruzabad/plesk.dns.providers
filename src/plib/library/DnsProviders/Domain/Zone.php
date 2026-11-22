<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class Zone
{
    /**
     * @param UnsupportedRecordCollection $unreadable records of the zone that
     *                                                cannot be represented
     */
    public function __construct(
        public ZoneName $name,
        public RecordSet $records,
        public UnsupportedRecordCollection $unreadable = new UnsupportedRecordCollection(),
    ) {
    }

    public function withRecords(RecordSet $records): self
    {
        return new self($this->name, $records, $this->unreadable);
    }
}
