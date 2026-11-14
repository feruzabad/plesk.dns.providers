<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use PleskExt\DnsProviders\Application\Exception\UserError;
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
            throw new UserError('errorManageConnections');
        }

        $label = trim($label);
        $apiToken = trim($apiToken);

        if ($label === '') {
            throw new UserError('errorLabelRequired');
        }

        if ($apiToken === '') {
            throw new UserError('errorTokenRequired');
        }

        $providerId = ProviderId::fromString('cloudflare');
        $factory = $this->providers->get($providerId);
        $secret = Secret::fromString(json_encode(['api_token' => $apiToken], JSON_THROW_ON_ERROR));
        $connectionId = ConnectionId::random();
        // The requested account is known to the client from the start: an
        // account API token can only be verified within its account.
        $requestedAccount = $accountId !== null && trim($accountId) !== ''
            ? ProviderAccountId::fromString(trim($accountId))
            : null;
        $transient = new ProviderConnection(
            $connectionId,
            $providerId,
            $actor->clientId,
            $label,
            $requestedAccount,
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
                throw new UserError('errorAccountUnavailable');
            }

            return $account;
        }

        if (count($accounts) === 1) {
            return $accounts->all()[0];
        }

        throw new UserError('errorAccountAmbiguous');
    }
}
