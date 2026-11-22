<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Port\ProviderOutageRepository;

final class InMemoryProviderOutages implements ProviderOutageRepository
{
    /** @var array<string, DateTimeImmutable> */
    private array $recorded = [];

    public function record(ProviderId $providerId, DateTimeImmutable $at): void
    {
        $this->recorded[$providerId->value] = $at;
    }

    public function lastRecorded(ProviderId $providerId): ?DateTimeImmutable
    {
        return $this->recorded[$providerId->value] ?? null;
    }

    public function clear(ProviderId $providerId): void
    {
        unset($this->recorded[$providerId->value]);
    }
}
