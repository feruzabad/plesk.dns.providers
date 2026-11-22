<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\ProviderId;

/**
 * When a provider last did not answer at all. Plesk waits for the
 * synchronization of every DNS change, so while a provider cannot be reached
 * the changes are left to the scheduled retry instead of each waiting for
 * the provider's timeout.
 */
interface ProviderOutageRepository
{
    public function record(ProviderId $providerId, DateTimeImmutable $at): void;

    public function lastRecorded(ProviderId $providerId): ?DateTimeImmutable;

    /**
     * Forgets the outage of a provider that answered again.
     */
    public function clear(ProviderId $providerId): void;
}
