<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use JsonException;
use PleskExt\DnsProviders\Domain\ProviderAccountId;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Port\Exception\AuthenticationFailed;

final readonly class CloudflareCredentials
{
    public function __construct(
        public Secret $apiToken,
        public ?ProviderAccountId $accountId,
    ) {
    }

    public static function fromSecret(Secret $secret): self
    {
        try {
            $payload = json_decode($secret->reveal(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new AuthenticationFailed('Cloudflare credentials must be valid JSON.', false, $exception);
        }

        if (!is_array($payload)) {
            throw new AuthenticationFailed('Cloudflare credentials must be a JSON object.');
        }

        $apiToken = $payload['api_token'] ?? null;

        if (!is_string($apiToken) || $apiToken === '') {
            throw new AuthenticationFailed('Cloudflare credentials must contain a non-empty api_token.');
        }

        $accountId = $payload['account_id'] ?? null;

        if ($accountId !== null && !is_string($accountId)) {
            throw new AuthenticationFailed('Cloudflare credentials account_id must be a string.');
        }

        return new self(
            Secret::fromString($apiToken),
            $accountId === null ? null : ProviderAccountId::fromString($accountId),
        );
    }
}
