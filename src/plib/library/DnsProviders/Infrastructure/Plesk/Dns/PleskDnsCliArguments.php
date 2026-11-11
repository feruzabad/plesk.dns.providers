<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\AaaaRecord;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\CaaRecord;
use PleskExt\DnsProviders\Domain\CnameRecord;
use PleskExt\DnsProviders\Domain\DsRecord;
use PleskExt\DnsProviders\Domain\HttpsRecord;
use PleskExt\DnsProviders\Domain\MxRecord;
use PleskExt\DnsProviders\Domain\NsRecord;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\SrvRecord;
use PleskExt\DnsProviders\Domain\TlsaRecord;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Domain\ZoneName;

/**
 * Describes a record to `plesk bin dns --add` / `--del`.
 *
 * The forms were verified on Plesk 18.0.82. Anything the utility cannot
 * express is rejected here instead of being written approximately.
 */
final class PleskDnsCliArguments
{
    /**
     * @return list<string> the arguments after `--add <domain>` or `--del <domain>`
     */
    public static function forRecord(ZoneName $zone, Record $record): array
    {
        $host = self::relativeName($zone, $record->name->value);

        return match (true) {
            $record instanceof ARecord => ['-a', $host, '-ip', $record->address->value],
            $record instanceof AaaaRecord => ['-aaaa', $host, '-ip', $record->address->value],
            $record instanceof CnameRecord => ['-cname', $host, '-canonical', $record->target->value],
            $record instanceof NsRecord => ['-ns', $host, '-nameserver', $record->nameserver->value],
            $record instanceof MxRecord => [
                '-mx', $host,
                '-mailexchanger', $record->exchange->value,
                '-priority', (string) $record->priority,
            ],
            $record instanceof TxtRecord => ['-txt', $record->text, '-domain', $host],
            $record instanceof DsRecord => [
                '-ds',
                sprintf('%d %d %d %s', $record->keyTag, $record->algorithm, $record->digestType, $record->digest),
                '-domain', $host,
            ],
            $record instanceof CaaRecord => self::caa($record, $host),
            $record instanceof SrvRecord => self::srv($record, $host),
            $record instanceof TlsaRecord => self::tlsa($record, $host),
            $record instanceof HttpsRecord => self::https($record, $host),
            default => throw new InvalidArgumentException(sprintf(
                'Plesk cannot store %s records in a domain zone.',
                $record->type()->value,
            )),
        };
    }

    /**
     * @return list<string> empty when Plesk's default TTL applies
     */
    public static function ttl(Record $record): array
    {
        return $record->ttl->isAuto() ? [] : ['-ttl', (string) $record->ttl->secondsOr(0)];
    }

    private static function relativeName(ZoneName $zone, string $name): string
    {
        if ($name === $zone->value) {
            return '';
        }

        $suffix = '.' . $zone->value;

        if (!str_ends_with($name, $suffix)) {
            throw new InvalidArgumentException(sprintf('Record "%s" is outside the zone "%s".', $name, $zone->value));
        }

        return substr($name, 0, -strlen($suffix));
    }

    /**
     * @return list<string>
     */
    private static function caa(CaaRecord $record, string $host): array
    {
        if ($record->flags !== 0) {
            throw new InvalidArgumentException('Plesk can only store CAA records with flags 0.');
        }

        return ['-caa', $record->value, '-domain', $host, '-tag', $record->tag->value];
    }

    /**
     * @return list<string>
     */
    private static function srv(SrvRecord $record, string $host): array
    {
        [$service, $protocol, $subdomain] = self::serviceLabels($host, 'SRV');

        return [
            '-srv', $subdomain,
            '-srv-priority', (string) $record->priority,
            '-srv-weight', (string) $record->weight,
            '-srv-port', (string) $record->port,
            '-srv-protocol', $protocol,
            '-srv-service', $service,
            '-srv-target-host', $record->target->value,
        ];
    }

    /**
     * @return list<string>
     */
    private static function tlsa(TlsaRecord $record, string $host): array
    {
        [$port, $protocol, $subdomain] = self::serviceLabels($host, 'TLSA');

        if (preg_match('/^\d+$/', $port) !== 1) {
            throw new InvalidArgumentException(sprintf('TLSA record name "%s" does not start with a port.', $host));
        }

        return [
            '-tlsa', $subdomain,
            '-tlsa-port', $port,
            '-tlsa-protocol', $protocol,
            '-tlsa-usage', (string) $record->usage,
            '-tlsa-selector', (string) $record->selector,
            '-tlsa-matching', (string) $record->matchingType,
            '-tlsa-cert-data', $record->certificate,
        ];
    }

    /**
     * Splits `_service._protocol[.sub]` into its unprefixed labels and the rest.
     *
     * @return array{string, string, string}
     */
    private static function serviceLabels(string $host, string $type): array
    {
        if (preg_match('/^_([^.]+)\._([^.]+)(?:\.(.+))?$/', $host, $matches) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '%s record name "%s" is not of the form _service._protocol.',
                $type,
                $host,
            ));
        }

        return [$matches[1], $matches[2], $matches[3] ?? ''];
    }

    /**
     * @return list<string>
     */
    private static function https(HttpsRecord $record, string $host): array
    {
        $arguments = [
            '-https', $host,
            '-https-priority', (string) $record->priority,
            '-https-target-host', $record->target->isRoot() ? '' : $record->target->value,
        ];
        $parameters = preg_split('/\s+/', trim($record->parameters), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($parameters === false ? [] : $parameters as $parameter) {
            [$key, $value] = array_pad(explode('=', $parameter, 2), 2, '');
            $value = trim($value, '"');

            $option = match ($key) {
                'alpn' => '-https-protocols',
                'port' => '-https-target-port',
                'ipv4hint' => '-https-ipv4-hint',
                'ipv6hint' => '-https-ipv6-hint',
                'no-default-alpn' => '-https-force-protocols',
                default => throw new InvalidArgumentException(sprintf(
                    'Plesk cannot store the HTTPS parameter "%s".',
                    $key,
                )),
            };

            array_push($arguments, $option, $key === 'no-default-alpn' ? 'true' : $value);
        }

        return $arguments;
    }
}
