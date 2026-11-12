<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskDnsCliArguments;
use PleskExt\DnsProviders\Port\DnsZoneWriter;
use PleskExt\DnsProviders\Port\Exception\ZoneWriteFailed;
use pm_ApiCli;
use pm_Dns_Record;
use pm_Domain;
use Throwable;

/**
 * Writes records through `plesk bin dns`, so Plesk validates every record and
 * updates its own DNS service exactly as it does for a change made in the UI.
 */
final class PleskDnsZoneWriter implements DnsZoneWriter
{
    public function add(ZoneName $zone, Record $record): void
    {
        $this->run('--add', $zone, $record, PleskDnsCliArguments::ttl($record));
    }

    public function remove(ZoneName $zone, Record $record): void
    {
        try {
            $this->run('--del', $zone, $record, []);
        } catch (ZoneWriteFailed $exception) {
            // The dns CLI cannot find a TXT value that ends with "-" (a DKIM
            // key record uses "o=-"). Plesk's record API removes it by ID and
            // still goes through Plesk's DNS manager.
            if ($record instanceof TxtRecord && $this->removeTxtByRecordApi($zone, $record)) {
                return;
            }

            throw $exception;
        }
    }

    private function removeTxtByRecordApi(ZoneName $zone, TxtRecord $record): bool
    {
        try {
            $dnsZone = pm_Domain::getByName($zone->value)->getDnsZone();
        } catch (Throwable) {
            return false;
        }

        $host = $record->name->value . '.';
        $match = null;

        foreach ($dnsZone->getRecords() as $candidate) {
            if (!$candidate instanceof pm_Dns_Record) {
                continue;
            }

            if ($candidate->getType() !== 'TXT' || $candidate->getHost() !== $host || $candidate->getValue() !== $record->text) {
                continue;
            }

            if ($match !== null) {
                // Two records with the same value: do not guess.
                return false;
            }

            $match = $candidate;
        }

        if ($match === null) {
            return false;
        }

        try {
            $match->remove();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param list<string> $extra
     */
    private function run(string $command, ZoneName $zone, Record $record, array $extra): void
    {
        try {
            $arguments = [$command, $zone->value, ...PleskDnsCliArguments::forRecord($zone, $record), ...$extra];
        } catch (InvalidArgumentException $exception) {
            throw new ZoneWriteFailed($exception->getMessage(), 0, $exception);
        }

        try {
            $result = pm_ApiCli::call('dns', $arguments, pm_ApiCli::RESULT_FULL);
        } catch (Throwable $exception) {
            throw new ZoneWriteFailed($exception->getMessage(), 0, $exception);
        }

        if (!is_array($result)) {
            throw new ZoneWriteFailed('Plesk returned an unexpected result for the DNS command.');
        }

        $code = $result['code'] ?? null;

        if ($code === 0) {
            return;
        }

        $stderr = $result['stderr'] ?? '';
        $stdout = $result['stdout'] ?? '';
        $output = trim((is_string($stderr) ? $stderr : '') . ' ' . (is_string($stdout) ? $stdout : ''));

        throw new ZoneWriteFailed($output !== '' ? $output : 'Plesk rejected the DNS record.');
    }
}
