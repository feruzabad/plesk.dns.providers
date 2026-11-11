<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\CredentialSchema;
use PleskExt\DnsProviders\Domain\ProviderCapabilities;
use PleskExt\DnsProviders\Domain\ProviderConnection;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Domain\Secret;

interface ProviderFactory
{
    public function providerId(): ProviderId;

    public function capabilities(): ProviderCapabilities;

    public function credentialSchema(): CredentialSchema;

    public function create(ProviderConnection $connection, Secret $secret): ProviderClient;
}
