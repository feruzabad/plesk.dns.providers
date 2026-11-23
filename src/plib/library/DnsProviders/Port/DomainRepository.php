<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\PleskDomain;
use PleskExt\DnsProviders\Domain\PleskDomainCollection;
use PleskExt\DnsProviders\Domain\ZoneName;

interface DomainRepository
{
    public function find(DomainId $id): ?PleskDomain;

    public function findByZoneName(ZoneName $name): ?PleskDomain;

    public function listHostedBy(ClientId $clientId): PleskDomainCollection;
}
