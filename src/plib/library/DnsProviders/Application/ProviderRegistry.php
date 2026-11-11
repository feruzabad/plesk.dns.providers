<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use InvalidArgumentException;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Port\ProviderFactory;

final class ProviderRegistry
{
    /** @var array<string, ProviderFactory> */
    private array $factories;

    public function __construct(ProviderFactory ...$factories)
    {
        $this->factories = [];

        foreach ($factories as $factory) {
            $this->factories[$factory->providerId()->value] = $factory;
        }
    }

    public function get(ProviderId $providerId): ProviderFactory
    {
        if (!array_key_exists($providerId->value, $this->factories)) {
            throw new InvalidArgumentException(sprintf('Provider "%s" is not registered.', $providerId->value));
        }

        return $this->factories[$providerId->value];
    }

    /**
     * @return list<ProviderFactory>
     */
    public function all(): array
    {
        return array_values($this->factories);
    }
}
