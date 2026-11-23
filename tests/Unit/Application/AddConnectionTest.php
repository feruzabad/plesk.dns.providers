<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Application\AddConnection;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Application\ProviderRegistry;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ClientType;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;
use PleskExt\DnsProviders\Port\ProviderFactory;

final class AddConnectionTest extends TestCase
{
    private int $providerCalls = 0;

    public function testRejectsALabelLongerThan255Characters(): void
    {
        $this->assertRejected('errorLabelTooLong', str_repeat('L', 256), null);
    }

    public function testAcceptsA255CharacterLabelOfMultibyteCharacters(): void
    {
        // The limit is in characters, like the database column.
        try {
            $this->addConnection()->add($this->admin(), str_repeat('ü', 255), 'token', 'not an id!');
        } catch (UserError $error) {
            self::assertSame('errorAccountIdInvalid', $error->messageKey, 'The label must pass.');
        }
    }

    public function testRejectsAMalformedAccountId(): void
    {
        $this->assertRejected('errorAccountIdInvalid', 'Label', 'not an id!');
    }

    private function assertRejected(string $messageKey, string $label, ?string $accountId): void
    {
        try {
            $this->addConnection()->add($this->admin(), $label, 'token', $accountId);
            self::fail('The connection must be refused.');
        } catch (UserError $error) {
            self::assertSame($messageKey, $error->messageKey);
        }

        self::assertSame(0, $this->providerCalls, 'Nothing may be sent to the provider.');
    }

    private function addConnection(): AddConnection
    {
        $factory = self::createStub(ProviderFactory::class);
        $factory->method('providerId')->willReturn(ProviderId::fromString('cloudflare'));
        $factory->method('create')->willReturnCallback(function (): never {
            $this->providerCalls++;
            self::fail('The provider must not be called.');
        });

        return new AddConnection(
            new ProviderRegistry($factory),
            self::createStub(ConnectionRepository::class),
            self::createStub(CredentialVault::class),
        );
    }

    private function admin(): Actor
    {
        return new Actor(ClientId::fromInt(1), ClientType::Admin, true);
    }
}
