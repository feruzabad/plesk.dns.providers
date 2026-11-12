<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\ProxyHost;
use PleskExt\DnsProviders\Domain\ProxyPolicy;
use PleskExt\DnsProviders\Domain\RecordName;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\DnsZoneRepository;
use PleskExt\DnsProviders\Port\RecordProxyRepository;

/**
 * Proxying of a bound zone: a default for the zone and a choice per host name.
 */
final readonly class ConfigureBinding
{
    public function __construct(
        private BindingRepository $bindings,
        private DnsZoneRepository $dnsZones,
        private RecordProxyRepository $recordProxy,
    ) {
    }

    /**
     * The host names of the panel zone that can be proxied, with their
     * current state.
     *
     * @return list<ProxyHost>
     */
    public function proxyHosts(Actor $actor, DomainId $domainId): array
    {
        return $this->hosts($this->managedBinding($actor, $domainId));
    }

    /**
     * @param bool $default applies to host names without a choice, such as
     *                      records added later
     * @param array<string, bool> $choices by host name; names that are not in
     *                                     the zone are ignored
     */
    public function setProxy(Actor $actor, DomainId $domainId, bool $default, array $choices): DomainBinding
    {
        $binding = $this->managedBinding($actor, $domainId);
        $bindingId = $binding->id;

        if ($bindingId === null) {
            throw new UserError('errorBindingNotFound');
        }

        $stored = [];

        // Every host of the zone gets an explicit choice. Changing the
        // default later then affects new records only, not these.
        foreach ($this->hosts($binding) as $host) {
            $stored[$host->name->value] = $choices[$host->name->value] ?? $host->proxied;
        }

        $this->recordProxy->replace($bindingId, $stored);

        return $this->bindings->save($binding->withProxy($default));
    }

    private function managedBinding(Actor $actor, DomainId $domainId): DomainBinding
    {
        if (!$actor->canAccessExtension()) {
            throw new UserError('errorConfigureDomains');
        }

        $binding = $this->bindings->findByDomainId($domainId);

        if ($binding === null || !$binding->managedByClientId->equals($actor->clientId)) {
            throw new UserError('errorBindingNotFound');
        }

        return $binding;
    }

    /**
     * @return list<ProxyHost>
     */
    private function hosts(DomainBinding $binding): array
    {
        $choices = $binding->id === null ? [] : $this->recordProxy->choices($binding->id);
        $withChoices = $this->dnsZones->load($binding->zoneName, new ProxyPolicy($binding->proxyWebRecords, $choices))->records
            ->withoutNameserverGlue($binding->zoneName)
            ->withoutApexNameservers($binding->zoneName);
        // Loaded once more with everything proxied: a name that still comes
        // back unproxied is one that mail or name service depends on.
        $allProxied = $this->dnsZones->load($binding->zoneName, new ProxyPolicy(true))->records
            ->withoutNameserverGlue($binding->zoneName)
            ->withoutApexNameservers($binding->zoneName);
        $protected = [];

        foreach ($allProxied as $record) {
            if ($record->type()->isProxyable() && !$record->options->boolOr('proxied', false)) {
                $protected[$record->name->value] = true;
            }
        }

        $records = [];
        $proxied = [];

        foreach ($withChoices as $record) {
            if (!$record->type()->isProxyable()) {
                continue;
            }

            $records[$record->name->value][] = $record;
            $proxied[$record->name->value] = $record->options->boolOr('proxied', false);
        }

        ksort($records);
        $hosts = [];

        foreach ($records as $name => $hostRecords) {
            $hosts[] = new ProxyHost(
                RecordName::fromString($name),
                $hostRecords,
                $proxied[$name],
                array_key_exists($name, $protected),
            );
        }

        return $hosts;
    }
}
