<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ConnectionStatus;
use PleskExt\DnsProviders\Domain\ProviderAccountId;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\Secret;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\CredentialVault;

final readonly class AddConnection
{
    public function __construct(
        private ProviderRegistry $providers,
        private ConnectionRepository $connections,
        private CredentialVault $credentials,
    ) {
    }

    public function add(
        Actor $actor,
        string $label,
        string $apiToken,
        ?string $accountId = null,
    ): ProviderConnection {
        if (!$actor->canAccessExtension()) {
            throw new InvalidArgumentException('The current account cannot manage DNS provider connections.');
        }

        $label = trim($label);
        $apiToken = trim($apiToken);

        if ($label === '') {
            throw new InvalidArgumentException('A connection label is required.');
        }

        if ($apiToken === '') {
            throw new InvalidArgumentException('A provider API token is required.');
        }

        $providerId = ProviderId::fromString('cloudflare');
        $factory = $this->providers->get($providerId);
        $secret = Secret::fromString(json_encode(['api_token' => $apiToken], JSON_THROW_ON_ERROR));
        $connectionId = ConnectionId::random();
        $transient = new ProviderConnection(
            $connectionId,
            $providerId,
            $actor->clientId,
            $label,
            null,
            ConnectionStatus::Pending,
        );
        $client = $factory->create($transient, $secret);
        $client->verifyCredentials();
        $accounts = $client->listAccounts();
        $account = $this->selectAccount($accounts, $accountId);
        $connection = new ProviderConnection(
            $connectionId,
            $providerId,
            $actor->clientId,
            $label,
            $account->id,
            ConnectionStatus::Active,
        );

        $this->connections->save($connection);
        $this->credentials->store($connectionId, $secret);

        return $connection;
    }

    private function selectAccount(
        \PleskExt\DnsProviders\Domain\ProviderAccountCollection $accounts,
        ?string $accountId,
    ): \PleskExt\DnsProviders\Domain\ProviderAccount {
        if ($accountId !== null && trim($accountId) !== '') {
            $account = $accounts->find(ProviderAccountId::fromString(trim($accountId)));

            if ($account === null) {
                throw new InvalidArgumentException('The selected Cloudflare account is not available to this token.');
            }

            return $account;
        }

        if (count($accounts) === 1) {
            return $accounts->all()[0];
        }

        throw new InvalidArgumentException('The token can access multiple Cloudflare accounts; specify an account ID.');
    }
}
