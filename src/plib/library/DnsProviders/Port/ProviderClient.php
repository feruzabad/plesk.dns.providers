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
use PleskExt\DnsProviders\Domain\RecordPlan;
use PleskExt\DnsProviders\Domain\RecordSet;
use PleskExt\DnsProviders\Domain\UnsupportedRecordCollection;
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

    /**
     * Reconciles the provider zone with the desired records. The apex NS
     * records and the address records of the name servers they name belong
     * to the provider and are left alone, as are address records at the
     * given name-server host names of the panel.
     *
     * Provider records with the type and name of an unreadable panel record
     * are kept: the panel has a value there that is not in the desired set.
     *
     * @param list<string> $nameserverHosts host names of the panel's own apex name servers
     * @param UnsupportedRecordCollection|null $unreadable records of the panel zone that could not be read
     */
    public function applyRecords(
        ProviderZone $zone,
        RecordSet $desired,
        array $nameserverHosts = [],
        ?UnsupportedRecordCollection $unreadable = null,
    ): ApplyResult;

    /**
     * What applyRecords would do with the same arguments, without changing
     * the zone: the records it would create, update, delete, and keep, and
     * the desired records it would refuse. The plan does not carry the
     * unreadable panel records; the caller adds them.
     *
     * @param list<string> $nameserverHosts host names of the panel's own apex name servers
     * @param UnsupportedRecordCollection|null $unreadable records of the panel zone that could not be read
     */
    public function planRecords(
        ProviderZone $zone,
        RecordSet $desired,
        array $nameserverHosts = [],
        ?UnsupportedRecordCollection $unreadable = null,
    ): RecordPlan;
}
