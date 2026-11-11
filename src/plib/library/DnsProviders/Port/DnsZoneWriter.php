<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\Exception\ZoneWriteFailed;

/**
 * Changes the records of a zone in the hosting panel.
 */
interface DnsZoneWriter
{
    /**
     * @throws ZoneWriteFailed
     */
    public function add(ZoneName $zone, Record $record): void;

    /**
     * @throws ZoneWriteFailed
     */
    public function remove(ZoneName $zone, Record $record): void;
}
