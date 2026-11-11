<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class ProviderConnection
{
    public function __construct(
        public ConnectionId $id,
        public ProviderId $providerId,
        public ClientId $ownerClientId,
        public string $label,
        public ?ProviderAccountId $externalAccountId,
        public ConnectionStatus $status,
    ) {
        Assertion::notEmpty($label);
        Assertion::maxLength($label, 255);
    }

    public function withStatus(ConnectionStatus $status): self
    {
        return new self(
            $this->id,
            $this->providerId,
            $this->ownerClientId,
            $this->label,
            $this->externalAccountId,
            $status,
        );
    }

    public function withAccount(?ProviderAccountId $accountId): self
    {
        return new self(
            $this->id,
            $this->providerId,
            $this->ownerClientId,
            $this->label,
            $accountId,
            $this->status,
        );
    }
}
