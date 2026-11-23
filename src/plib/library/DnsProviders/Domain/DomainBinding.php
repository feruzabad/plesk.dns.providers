<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use DateTimeImmutable;

final readonly class DomainBinding
{
    public function __construct(
        public ?BindingId $id,
        public DomainId $domainId,
        public ConnectionId $connectionId,
        public ProviderZoneId $providerZoneId,
        public ZoneName $zoneName,
        public BindingMode $mode,
        public BindingStatus $status,
        public ClientId $managedByClientId,
        public ClientId $domainOwnerClientId,
        public bool $autoSync,
        public bool $proxyWebRecords,
        public ?string $lastError,
        public ?DateTimeImmutable $lastSyncedAt,
    ) {
    }

    public function withId(BindingId $id): self
    {
        return new self(
            $id,
            $this->domainId,
            $this->connectionId,
            $this->providerZoneId,
            $this->zoneName,
            $this->mode,
            $this->status,
            $this->managedByClientId,
            $this->domainOwnerClientId,
            $this->autoSync,
            $this->proxyWebRecords,
            $this->lastError,
            $this->lastSyncedAt,
        );
    }

    public function withProxy(bool $proxyWebRecords): self
    {
        return new self(
            $this->id,
            $this->domainId,
            $this->connectionId,
            $this->providerZoneId,
            $this->zoneName,
            $this->mode,
            $this->status,
            $this->managedByClientId,
            $this->domainOwnerClientId,
            $this->autoSync,
            $proxyWebRecords,
            $this->lastError,
            $this->lastSyncedAt,
        );
    }

    public function withStatus(
        BindingStatus $status,
        ?string $lastError = null,
        ?DateTimeImmutable $lastSyncedAt = null,
    ): self {
        return new self(
            $this->id,
            $this->domainId,
            $this->connectionId,
            $this->providerZoneId,
            $this->zoneName,
            $this->mode,
            $status,
            $this->managedByClientId,
            $this->domainOwnerClientId,
            $this->autoSync,
            $this->proxyWebRecords,
            $lastError,
            $lastSyncedAt ?? $this->lastSyncedAt,
        );
    }

    public function isOrphaned(): bool
    {
        return $this->status === BindingStatus::Orphaned;
    }
}
