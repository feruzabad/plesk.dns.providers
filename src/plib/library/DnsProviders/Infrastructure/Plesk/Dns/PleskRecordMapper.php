<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\AaaaRecord;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\CaaRecord;
use PleskExt\DnsProviders\Domain\CaaTag;
use PleskExt\DnsProviders\Domain\CnameRecord;
use PleskExt\DnsProviders\Domain\DomainName;
use PleskExt\DnsProviders\Domain\DsRecord;
use PleskExt\DnsProviders\Domain\HttpsRecord;
use PleskExt\DnsProviders\Domain\IpAddress;
use PleskExt\DnsProviders\Domain\MxRecord;
use PleskExt\DnsProviders\Domain\NsRecord;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\PtrRecord;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordOptions;
use PleskExt\DnsProviders\Domain\RecordType;
use PleskExt\DnsProviders\Domain\SrvRecord;
use PleskExt\DnsProviders\Domain\TlsaRecord;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;

final class PleskRecordMapper
{
    public function toDomain(PleskRecordPayload $payload, ?ProxyPolicy $proxy = null): Record
    {
        $type = RecordType::fromPlesk($payload->type);
        $name = RecordName::fromString($payload->host);
        $ttl = Ttl::fromPlesk($payload->ttl);
        $options = $this->options($type, $name, $proxy ?? new ProxyPolicy());

        return match ($type) {
            RecordType::A => new ARecord($name, $ttl, IpAddress::fromString($payload->value), $options),
            RecordType::AAAA => new AaaaRecord($name, $ttl, IpAddress::fromString($payload->value), $options),
            RecordType::CNAME => new CnameRecord($name, $ttl, DomainName::fromString($payload->value), $options),
            RecordType::NS => new NsRecord($name, $ttl, DomainName::fromString($payload->value), $options),
            RecordType::PTR => new PtrRecord($name, $ttl, DomainName::fromString($payload->value), $options),
            RecordType::MX => new MxRecord(
                $name,
                $ttl,
                $this->int($payload->opt, 'MX priority'),
                DomainName::fromString($payload->value),
                $options,
            ),
            RecordType::TXT => new TxtRecord($name, $ttl, $payload->value, $options),
            RecordType::SRV => $this->srv($payload, $name, $ttl, $options),
            RecordType::CAA => $this->caa($payload, $name, $ttl, $options),
            RecordType::DS => $this->ds($payload, $name, $ttl, $options),
            RecordType::TLSA => $this->tlsa($payload, $name, $ttl, $options),
            RecordType::HTTPS => $this->https($payload, $name, $ttl, $options),
        };
    }

    private function options(RecordType $type, RecordName $name, ProxyPolicy $proxy): RecordOptions
    {
        if (!$type->isProxyable()) {
            return RecordOptions::empty();
        }

        return RecordOptions::fromArray(['proxied' => $proxy->isProxied($name)]);
    }

    private function srv(PleskRecordPayload $payload, RecordName $name, Ttl $ttl, RecordOptions $options): SrvRecord
    {
        $parts = $this->parts($payload->opt, 3, 'SRV priority/weight/port');

        return new SrvRecord(
            $name,
            $ttl,
            $this->int($parts[0], 'SRV priority'),
            $this->int($parts[1], 'SRV weight'),
            $this->int($parts[2], 'SRV port'),
            DomainName::fromString($payload->value),
            $options,
        );
    }

    private function caa(PleskRecordPayload $payload, RecordName $name, Ttl $ttl, RecordOptions $options): CaaRecord
    {
        $parts = $this->parts($payload->opt, 2, 'CAA flags/tag');

        return new CaaRecord(
            $name,
            $ttl,
            $this->int($parts[0], 'CAA flags'),
            CaaTag::fromString($parts[1]),
            $payload->value,
            $options,
        );
    }

    private function ds(PleskRecordPayload $payload, RecordName $name, Ttl $ttl, RecordOptions $options): DsRecord
    {
        $parts = $this->parts($payload->value, 4, 'DS key tag/algorithm/digest type/digest');

        return new DsRecord(
            $name,
            $ttl,
            $this->int($parts[0], 'DS key tag'),
            $this->int($parts[1], 'DS algorithm'),
            $this->int($parts[2], 'DS digest type'),
            strtoupper($parts[3]),
            $options,
        );
    }

    private function tlsa(PleskRecordPayload $payload, RecordName $name, Ttl $ttl, RecordOptions $options): TlsaRecord
    {
        $parts = $this->parts($payload->opt, 3, 'TLSA usage/selector/matching type');

        return new TlsaRecord(
            $name,
            $ttl,
            $this->int($parts[0], 'TLSA usage'),
            $this->int($parts[1], 'TLSA selector'),
            $this->int($parts[2], 'TLSA matching type'),
            strtoupper($payload->value),
            $options,
        );
    }

    private function https(PleskRecordPayload $payload, RecordName $name, Ttl $ttl, RecordOptions $options): HttpsRecord
    {
        $value = trim($payload->value);
        $separator = strpos($value, ' ');
        $target = $separator === false ? $value : substr($value, 0, $separator);
        $parameters = $separator === false ? '' : trim(substr($value, $separator + 1));

        return new HttpsRecord(
            $name,
            $ttl,
            $this->int($payload->opt, 'HTTPS priority'),
            DomainName::fromString($target),
            $parameters,
            $options,
        );
    }

    /**
     * @return list<string>
     */
    private function parts(string $value, int $expected, string $label): array
    {
        $parts = preg_split('/\s+/', trim($value));

        if ($parts === false || count($parts) !== $expected) {
            throw new InvalidArgumentException(sprintf('Invalid %s value "%s".', $label, $value));
        }

        return $parts;
    }

    private function int(string $value, string $label): int
    {
        if (preg_match('/^\d+$/', trim($value)) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid %s value "%s".', $label, $value));
        }

        return (int) trim($value);
    }
}
