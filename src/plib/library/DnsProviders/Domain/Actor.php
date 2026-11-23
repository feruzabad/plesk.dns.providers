<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class Actor
{
    public function __construct(
        public ClientId $clientId,
        public ClientType $type,
        public bool $hasManageDnsPermission,
    ) {
    }

    public function isAdmin(): bool
    {
        return $this->type === ClientType::Admin;
    }

    public function canAccessExtension(): bool
    {
        return match ($this->type) {
            ClientType::Admin => true,
            ClientType::Reseller => $this->hasManageDnsPermission,
            ClientType::Customer => false,
        };
    }
}
