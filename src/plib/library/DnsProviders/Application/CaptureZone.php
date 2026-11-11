<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ClientHierarchyRepository;
use PleskExt\DnsProviders\Port\DomainRepository;
use PleskExt\DnsProviders\Port\PendingBindingRepository;
use Throwable;

final readonly class CaptureZone
{
    /**
     * Plesk stores the choice immediately before it creates the domain, so a
     * choice that is still open after this time belongs to a failed creation.
     */
    private const INTENT_LIFETIME = '10 minutes';

    public function __construct(
        private DomainRepository $domains,
        private ClientHierarchyRepository $clients,
        private BindingRepository $bindings,
        private PendingBindingRepository $pendingBindings,
        private BindDomain $bindDomain,
        private SyncBinding $syncBinding,
    ) {
    }

    public function capture(ZoneName $zoneName): void
    {
        if ($this->bindings->findByZoneName($zoneName) !== null) {
            $this->syncBinding->syncForZone($zoneName);

            return;
        }

        $domain = $this->domains->findByZoneName($zoneName);

        if ($domain === null) {
            return;
        }

        $hostingProvider = $this->clients->load()->hostingProvider($domain->ownerClientId);
        $pending = $this->pendingBindings->consume(
            $hostingProvider,
            $zoneName,
            new DateTimeImmutable('-' . self::INTENT_LIFETIME),
        );

        if ($pending === null) {
            return;
        }

        try {
            $this->bindDomain->bindForHostingProvider(
                $hostingProvider,
                $domain->id,
                $pending->connectionId,
            );
        } catch (Throwable $exception) {
            // The domain stays on Plesk DNS. Keep the reason where the hosting
            // provider can see it instead of only in the panel log.
            $this->pendingBindings->markFailed($pending, $exception->getMessage());

            throw $exception;
        }

        $this->syncBinding->syncForZone($zoneName);
    }

    public function captureDeleted(ZoneName $zoneName): void
    {
        $this->pendingBindings->deleteForZone($zoneName);

        $binding = $this->bindings->findByZoneName($zoneName);

        if ($binding !== null) {
            $this->bindings->delete($binding);
        }
    }
}
