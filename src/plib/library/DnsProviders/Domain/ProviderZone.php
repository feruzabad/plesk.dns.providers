<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class ProviderZone
{
    public function __construct(
        public ProviderZoneId $id,
        public ZoneName $name,
        public ProviderAccountId $accountId,
        public ZoneStatus $status,
        public NameserverSet $nameservers,
    ) {
    }

    public function isActive(): bool
    {
        return $this->status === ZoneStatus::Active;
    }
}
