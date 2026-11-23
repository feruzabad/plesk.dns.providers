<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\ZoneName;

interface ZoneLock
{
    public function acquire(ZoneName $zoneName): bool;

    public function release(ZoneName $zoneName): void;
}
