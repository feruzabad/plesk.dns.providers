<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use PleskExt\DnsProviders\Domain\ProviderCapabilities;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\RecordOptionDefinition;
use PleskExt\DnsProviders\Domain\RecordOptionType;
use PleskExt\DnsProviders\Domain\RecordType;
use PleskExt\DnsProviders\Domain\RecordTypeSet;
use PleskExt\DnsProviders\Domain\TtlPolicy;

final class CloudflareCapabilities
{
    public const PROVIDER_ID = 'cloudflare';

    public static function create(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            ProviderId::fromString(self::PROVIDER_ID),
            RecordTypeSet::fromTypes(
                RecordType::A,
                RecordType::AAAA,
                RecordType::CNAME,
                RecordType::MX,
                RecordType::NS,
                RecordType::PTR,
                RecordType::TXT,
                RecordType::SRV,
                RecordType::CAA,
                RecordType::DS,
                RecordType::TLSA,
                RecordType::HTTPS,
            ),
            new TtlPolicy(60, 86400, true),
            true,
            true,
            [
                new RecordOptionDefinition(
                    'proxied',
                    'Proxy through Cloudflare',
                    RecordOptionType::BOOL,
                    false,
                    RecordTypeSet::fromTypes(RecordType::A, RecordType::AAAA, RecordType::CNAME),
                ),
            ],
            // "Record content exceeds the allowed length of 4096 wire format
            // bytes" (error 9015), observed 2026-11-21.
            maxTxtWireLength: 4096,
        );
    }

    private function __construct()
    {
    }
}
