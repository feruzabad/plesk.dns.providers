<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

final readonly class PleskPtrPayload
{
    public function __construct(
        public string $ipAddress,
        public string $hostname,
    ) {
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            PleskPayload::string($payload, 'ip_address'),
            PleskPayload::string($payload, 'hostname'),
        );
    }
}
