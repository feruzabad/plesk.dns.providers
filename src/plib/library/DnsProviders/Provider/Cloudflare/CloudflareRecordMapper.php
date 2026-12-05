<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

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
use PleskExt\DnsProviders\Domain\PtrRecord;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Domain\RecordOptions;
use PleskExt\DnsProviders\Domain\RecordType;
use PleskExt\DnsProviders\Domain\SrvRecord;
use PleskExt\DnsProviders\Domain\TlsaRecord;
use PleskExt\DnsProviders\Domain\Ttl;
use PleskExt\DnsProviders\Domain\TxtRecord;

final class CloudflareRecordMapper
{
    /**
     * @return array<string, mixed>
     */
    public function toPayload(Record $record): array
    {
        $payload = [
            'type' => $record->type()->value,
            'name' => $record->name->value,
            'ttl' => $record->ttl->isAuto() ? 1 : $record->ttl->secondsOr(1),
        ];

        if ($record->type()->isProxyable() && $record->options->has('proxied')) {
            $proxied = $record->options->bool('proxied');
            $payload['proxied'] = $proxied;

            if ($proxied) {
                $payload['ttl'] = 1;
            }
        }

        return match (true) {
            $record instanceof ARecord,
            $record instanceof AaaaRecord => $payload + ['content' => $record->address->value],
            $record instanceof CnameRecord => $payload + ['content' => $record->target->value],
            $record instanceof NsRecord => $payload + ['content' => $record->nameserver->value],
            $record instanceof PtrRecord => $payload + ['content' => $record->target->value],
            $record instanceof MxRecord => $payload + [
                'content' => $record->exchange->value,
                'priority' => $record->priority,
            ],
            $record instanceof TxtRecord => $payload + [
                'content' => CloudflareTxtContent::encode($record->text, CloudflareCapabilities::MAX_TXT_WIRE_LENGTH),
            ],
            $record instanceof SrvRecord => $payload + ['data' => [
                'priority' => $record->priority,
                'weight' => $record->weight,
                'port' => $record->port,
                'target' => $record->target->value,
            ]],
            $record instanceof CaaRecord => $payload + ['data' => [
                'flags' => $record->flags,
                'tag' => $record->tag->value,
                'value' => $record->value,
            ]],
            $record instanceof DsRecord => $payload + ['data' => [
                'key_tag' => $record->keyTag,
                'algorithm' => $record->algorithm,
                'digest_type' => $record->digestType,
                'digest' => $record->digest,
            ]],
            $record instanceof TlsaRecord => $payload + ['data' => [
                'usage' => $record->usage,
                'selector' => $record->selector,
                'matching_type' => $record->matchingType,
                'certificate' => $record->certificate,
            ]],
            $record instanceof HttpsRecord => $payload + ['data' => [
                'priority' => $record->priority,
                'target' => $record->target->value,
                'value' => $record->parameters,
            ]],
            default => throw new \LogicException('Unhandled record type.'),
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function toDomain(array $payload): Record
    {
        $type = RecordType::fromCloudflare(CloudflarePayload::string($payload, 'type'));
        $name = RecordName::fromString(CloudflarePayload::string($payload, 'name'));
        $ttl = $this->ttl($payload);
        $options = $this->options($payload, $type);

        return match ($type) {
            RecordType::A => new ARecord(
                $name,
                $ttl,
                IpAddress::fromString(CloudflarePayload::string($payload, 'content')),
                $options,
            ),
            RecordType::AAAA => new AaaaRecord(
                $name,
                $ttl,
                IpAddress::fromString(CloudflarePayload::string($payload, 'content')),
                $options,
            ),
            RecordType::CNAME => new CnameRecord(
                $name,
                $ttl,
                DomainName::fromString(CloudflarePayload::string($payload, 'content')),
                $options,
            ),
            RecordType::NS => new NsRecord(
                $name,
                $ttl,
                DomainName::fromString(CloudflarePayload::string($payload, 'content')),
                $options,
            ),
            RecordType::PTR => new PtrRecord(
                $name,
                $ttl,
                DomainName::fromString(CloudflarePayload::string($payload, 'content')),
                $options,
            ),
            RecordType::MX => new MxRecord(
                $name,
                $ttl,
                CloudflarePayload::int($payload, 'priority'),
                DomainName::fromString(CloudflarePayload::string($payload, 'content')),
                $options,
            ),
            RecordType::TXT => new TxtRecord(
                $name,
                $ttl,
                CloudflareTxtContent::decode(CloudflarePayload::string($payload, 'content')),
                $options,
            ),
            RecordType::SRV => $this->srv($payload, $name, $ttl, $options),
            RecordType::CAA => $this->caa($payload, $name, $ttl, $options),
            RecordType::DS => $this->ds($payload, $name, $ttl, $options),
            RecordType::TLSA => $this->tlsa($payload, $name, $ttl, $options),
            RecordType::HTTPS => $this->https($payload, $name, $ttl, $options),
        };
    }

    /**
     * Whether a stored record is in a notation the extension no longer
     * writes: TXT content without quotes, which the Cloudflare dashboard
     * flags, unless the extension writes that value unquoted too.
     *
     * @param array<string, mixed> $payload
     */
    public function hasFormatDrift(array $payload): bool
    {
        $content = $payload['content'] ?? null;

        // Unquoted content is its own value.
        return ($payload['type'] ?? null) === RecordType::TXT->value
            && is_string($content)
            && $content !== ''
            && !CloudflareTxtContent::isQuoted($content)
            && CloudflareTxtContent::encode($content, CloudflareCapabilities::MAX_TXT_WIRE_LENGTH) !== $content;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function ttl(array $payload): Ttl
    {
        $ttl = CloudflarePayload::int($payload, 'ttl');

        return $ttl === 1 ? Ttl::auto() : Ttl::seconds($ttl);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function options(array $payload, RecordType $type): RecordOptions
    {
        if (!$type->isProxyable()) {
            return RecordOptions::empty();
        }

        return RecordOptions::fromArray([
            'proxied' => CloudflarePayload::boolOr($payload, 'proxied', false),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function srv(array $payload, RecordName $name, Ttl $ttl, RecordOptions $options): SrvRecord
    {
        $data = CloudflarePayload::data($payload);

        return new SrvRecord(
            $name,
            $ttl,
            CloudflarePayload::int($data, 'priority'),
            CloudflarePayload::int($data, 'weight'),
            CloudflarePayload::int($data, 'port'),
            DomainName::fromString(CloudflarePayload::string($data, 'target')),
            $options,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function caa(array $payload, RecordName $name, Ttl $ttl, RecordOptions $options): CaaRecord
    {
        $data = CloudflarePayload::data($payload);

        return new CaaRecord(
            $name,
            $ttl,
            CloudflarePayload::int($data, 'flags'),
            CaaTag::fromString(CloudflarePayload::string($data, 'tag')),
            CloudflarePayload::string($data, 'value'),
            $options,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function ds(array $payload, RecordName $name, Ttl $ttl, RecordOptions $options): DsRecord
    {
        $data = CloudflarePayload::data($payload);

        return new DsRecord(
            $name,
            $ttl,
            CloudflarePayload::int($data, 'key_tag'),
            CloudflarePayload::int($data, 'algorithm'),
            CloudflarePayload::int($data, 'digest_type'),
            strtoupper(CloudflarePayload::string($data, 'digest')),
            $options,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function tlsa(array $payload, RecordName $name, Ttl $ttl, RecordOptions $options): TlsaRecord
    {
        $data = CloudflarePayload::data($payload);

        return new TlsaRecord(
            $name,
            $ttl,
            CloudflarePayload::int($data, 'usage'),
            CloudflarePayload::int($data, 'selector'),
            CloudflarePayload::int($data, 'matching_type'),
            strtoupper(CloudflarePayload::string($data, 'certificate')),
            $options,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function https(array $payload, RecordName $name, Ttl $ttl, RecordOptions $options): HttpsRecord
    {
        $data = CloudflarePayload::data($payload);

        return new HttpsRecord(
            $name,
            $ttl,
            CloudflarePayload::int($data, 'priority'),
            DomainName::fromString(CloudflarePayload::string($data, 'target')),
            CloudflarePayload::string($data, 'value'),
            $options,
        );
    }
}
