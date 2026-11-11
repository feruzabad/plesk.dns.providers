<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use PleskExt\DnsProviders\Domain\DomainName;
use PleskExt\DnsProviders\Domain\NameserverSet;
use PleskExt\DnsProviders\Domain\ProviderAccountId;
use PleskExt\DnsProviders\Domain\ProviderZone;
use PleskExt\DnsProviders\Domain\ProviderZoneId;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Domain\ZoneStatus;
use PleskExt\DnsProviders\Port\Exception\ProviderValidationFailed;

final class CloudflareZoneMapper
{
    /**
     * @param array<string, mixed> $payload
     */
    public function toDomain(array $payload): ProviderZone
    {
        $account = $payload['account'] ?? null;

        if (!is_array($account)) {
            throw new ProviderValidationFailed('Cloudflare zone payload has no account.');
        }

        /** @var array<string, mixed> $account */
        $nameservers = $payload['name_servers'] ?? [];

        if (!is_array($nameservers)) {
            throw new ProviderValidationFailed('Cloudflare zone payload has invalid nameservers.');
        }

        $domains = [];

        foreach ($nameservers as $nameserver) {
            if (!is_string($nameserver)) {
                throw new ProviderValidationFailed('Cloudflare zone payload has a non-string nameserver.');
            }

            $domains[] = DomainName::fromString($nameserver);
        }

        return new ProviderZone(
            ProviderZoneId::fromString(CloudflarePayload::string($payload, 'id')),
            ZoneName::fromString(CloudflarePayload::string($payload, 'name')),
            ProviderAccountId::fromString(CloudflarePayload::string($account, 'id')),
            $this->status(CloudflarePayload::string($payload, 'status')),
            new NameserverSet(...$domains),
        );
    }

    private function status(string $status): ZoneStatus
    {
        return match ($status) {
            'pending' => ZoneStatus::Pending,
            'active' => ZoneStatus::Active,
            'moved' => ZoneStatus::Moved,
            'deleted' => ZoneStatus::Deleted,
            default => ZoneStatus::Error,
        };
    }
}
