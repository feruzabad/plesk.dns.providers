<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use PleskExt\DnsProviders\Domain\CredentialField;
use PleskExt\DnsProviders\Domain\CredentialFieldType;
use PleskExt\DnsProviders\Domain\CredentialSchema;
use PleskExt\DnsProviders\Domain\ProviderCapabilities;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Port\ProviderClient;
use PleskExt\DnsProviders\Port\ProviderFactory;

final class CloudflareProviderFactory implements ProviderFactory
{
    private const BASE_URI = 'https://api.cloudflare.com/client/v4/';

    public function __construct(
        private readonly ?ClientInterface $http = null,
    ) {
    }

    public function providerId(): ProviderId
    {
        return $this->capabilities()->providerId;
    }

    public function capabilities(): ProviderCapabilities
    {
        return CloudflareCapabilities::create();
    }

    public function credentialSchema(): CredentialSchema
    {
        return new CredentialSchema(
            $this->providerId(),
            [
                new CredentialField(
                    'api_token',
                    'Cloudflare API token',
                    CredentialFieldType::Secret,
                    true,
                    'Use a token with Zone:Read, Zone:Edit, DNS:Read, and DNS:Edit permissions.',
                ),
            ],
        );
    }

    public function create(ProviderConnection $connection, Secret $secret): ProviderClient
    {
        $credentials = CloudflareCredentials::fromSecret($secret);
        $http = $this->http ?? new Client([
            'base_uri' => self::BASE_URI,
            'http_errors' => false,
            'timeout' => 30,
            'connect_timeout' => 10,
        ]);

        return new CloudflareClient(
            $http,
            $credentials->apiToken,
            $connection->externalAccountId ?? $credentials->accountId,
        );
    }
}
