<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class PleskDomain
{
    public function __construct(
        public DomainId $id,
        public ZoneName $name,
        public ClientId $ownerClientId,
        public ClientId $hostingProviderClientId,
        public bool $dnsEnabled,
    ) {
    }
}
