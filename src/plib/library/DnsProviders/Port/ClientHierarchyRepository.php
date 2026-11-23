<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\ClientHierarchy;

interface ClientHierarchyRepository
{
    public function load(): ClientHierarchy;
}
