<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\Zone;
use PleskExt\DnsProviders\Domain\ZoneName;

interface DnsZoneRepository
{
    public function load(ZoneName $name, bool $proxyWebRecords = false): Zone;
}
