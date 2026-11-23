<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

final readonly class PleskRecordPayload
{
    public function __construct(
        public string $host,
        public string $displayHost,
        public string $type,
        public string $displayValue,
        public string $opt,
        public string $value,
        public ?int $ttl,
    ) {
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            PleskPayload::string($payload, 'host'),
            PleskPayload::optionalString($payload, 'displayHost'),
            PleskPayload::string($payload, 'type'),
            PleskPayload::optionalString($payload, 'displayValue'),
            PleskPayload::optionalString($payload, 'opt'),
            PleskPayload::string($payload, 'value'),
            PleskPayload::nullableInt($payload, 'ttl'),
        );
    }
}
