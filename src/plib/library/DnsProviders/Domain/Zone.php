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

    /**
     * The records a provider gets. The zone's apex name servers and the
     * address records of their host names stay with the provider.
     */
    public function recordsToSynchronize(): RecordSet
    {
        return $this->records
            ->withoutNameserverGlue($this->name)
            ->withoutApexNameservers($this->name);
    }

    /**
     * @return list<string> the host names of the zone's own apex name servers
     */
    public function nameserverHosts(): array
    {
        return $this->records->apexNameserverNames($this->name);
    }
}
