<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Provider\Cloudflare;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ConnectionStatus;
use PleskExt\DnsProviders\Domain\CredentialFieldType;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\RecordType;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Port\Exception\AuthenticationFailed;
use PleskExt\DnsProviders\Provider\Cloudflare\CloudflareClient;
use PleskExt\DnsProviders\Provider\Cloudflare\CloudflareProviderFactory;

final class CloudflareProviderFactoryTest extends TestCase
{
    public function testCapabilitiesExposeCloudflareRecordsAndProxyOption(): void
    {
        $capabilities = (new CloudflareProviderFactory())->capabilities();

        self::assertSame('cloudflare', $capabilities->providerId->value);
        self::assertTrue($capabilities->supports(RecordType::A));
        self::assertTrue($capabilities->supports(RecordType::HTTPS));
        self::assertSame(60, $capabilities->ttlPolicy->minSeconds);
        self::assertTrue($capabilities->ttlPolicy->autoAllowed);
        self::assertNotNull($capabilities->optionFor('proxied', RecordType::A));
        self::assertNull($capabilities->optionFor('proxied', RecordType::TXT));
    }

    public function testCredentialSchemaDescribesSecretToken(): void
    {
        $schema = (new CloudflareProviderFactory())->credentialSchema();

        self::assertCount(1, $schema);
        self::assertSame('api_token', $schema->fields[0]->key);
        self::assertSame(CredentialFieldType::Secret, $schema->fields[0]->type);
        self::assertTrue($schema->fields[0]->required);
    }

    public function testCreatesClientFromJsonCredentials(): void
    {
        $factory = new CloudflareProviderFactory($this->http());

        $client = $factory->create(
            $this->connection(),
            Secret::fromString('{"api_token":"test-token"}'),
        );

        self::assertInstanceOf(CloudflareClient::class, $client);
        self::assertSame('cloudflare', $client->providerId()->value);
    }

    public function testRejectsMalformedCredentials(): void
    {
        $this->expectException(AuthenticationFailed::class);

        (new CloudflareProviderFactory($this->http()))->create(
            $this->connection(),
            Secret::fromString('{"not_a_token":"value"}'),
        );
    }

    private function http(): Client
    {
        return new Client([
            'handler' => HandlerStack::create(new MockHandler()),
            'http_errors' => false,
        ]);
    }

    private function connection(): ProviderConnection
    {
        return new ProviderConnection(
            ConnectionId::fromString('connection-1'),
            ProviderId::fromString('cloudflare'),
            ClientId::fromInt(1),
            'Example Cloudflare account',
            null,
            ConnectionStatus::Active,
        );
    }
}
