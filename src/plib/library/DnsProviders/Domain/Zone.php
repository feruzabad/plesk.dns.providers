<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class Zone
{
    public function __construct(
        public ZoneName $name,
        public RecordSet $records,
    ) {
    }

    public function withRecords(RecordSet $records): self
    {
        return new self($this->name, $records);
    }
}
