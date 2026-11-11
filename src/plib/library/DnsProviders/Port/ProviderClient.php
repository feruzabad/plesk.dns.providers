<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\ApplyResult;
use PleskExt\DnsProviders\Domain\ProviderAccountCollection;
use PleskExt\DnsProviders\Domain\ProviderAccountId;
use PleskExt\DnsProviders\Domain\ProviderCapabilities;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\ProviderZone;
use PleskExt\DnsProviders\Domain\ProviderZoneCollection;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Domain\ZoneSnapshot;

interface ProviderClient
{
    public function providerId(): ProviderId;

    public function capabilities(): ProviderCapabilities;

    public function verifyCredentials(): void;

    public function listAccounts(): ProviderAccountCollection;

    public function listZones(?ProviderAccountId $accountId = null): ProviderZoneCollection;

    public function findZone(ZoneName $name, ?ProviderAccountId $accountId = null): ?ProviderZone;

    public function createZone(ProviderAccountId $accountId, ZoneName $name): ProviderZone;

    public function deleteZone(ProviderZone $zone): void;

    public function snapshot(ProviderZone $zone): ZoneSnapshot;

    public function applyRecords(ProviderZone $zone, RecordSet $desired): ApplyResult;
}
