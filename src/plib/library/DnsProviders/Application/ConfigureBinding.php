<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Port\BindingRepository;

final readonly class ConfigureBinding
{
    public function __construct(
        private BindingRepository $bindings,
    ) {
    }

    public function setProxy(Actor $actor, DomainId $domainId, bool $proxyWebRecords): DomainBinding
    {
        if (!$actor->canAccessExtension()) {
            throw new InvalidArgumentException('The current account cannot configure domains.');
        }

        $binding = $this->bindings->findByDomainId($domainId);

        if ($binding === null || !$binding->managedByClientId->equals($actor->clientId)) {
            throw new InvalidArgumentException('The binding was not found.');
        }

        return $this->bindings->save($binding->withProxy($proxyWebRecords));
    }
}
