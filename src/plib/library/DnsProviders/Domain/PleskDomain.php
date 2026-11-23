<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class PleskDomain
{
    /**
     * @param bool $dnsSecondary whether Plesk serves the zone as a secondary,
     *                           with the records of another primary server
     */
    public function __construct(
        public DomainId $id,
        public ZoneName $name,
        public ClientId $ownerClientId,
        public ClientId $hostingProviderClientId,
        public bool $dnsEnabled,
        public bool $dnsSecondary = false,
    ) {
    }
}
