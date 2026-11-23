<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use DateTimeImmutable;

/**
 * A provider choice made while a domain is being created in Plesk.
 *
 * It is tied to the zone name and to the hosting provider that made the
 * choice, so it can only ever bind that domain.
 */
final readonly class PendingBinding
{
    public function __construct(
        public int $id,
        public ClientId $managedByClientId,
        public ConnectionId $connectionId,
        public ZoneName $zoneName,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $failedAt = null,
        public ?string $error = null,
    ) {
    }

    public function hasFailed(): bool
    {
        return $this->failedAt !== null;
    }
}
