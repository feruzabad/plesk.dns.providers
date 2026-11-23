<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\Zone;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\ZoneName;

interface DnsZoneRepository
{
    /**
     * @param ProxyPolicy|null $proxy which host names are proxied; none when null
     */
    public function load(ZoneName $name, ?ProxyPolicy $proxy = null): Zone;
}
