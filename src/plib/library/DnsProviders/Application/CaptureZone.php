<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use DateTimeImmutable;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Domain\BindingStatus;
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

    private const PAUSED_MESSAGE = UserError::STORED_PREFIX . 'noteSyncPaused';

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
            $this->pendingBindings->markFailed(
                $pending,
                $exception instanceof UserError ? $exception->storedMessage() : $exception->getMessage(),
            );

            throw $exception;
        }

        $this->syncBinding->syncForZone($zoneName);
    }

    /**
     * Records a DNS change that must not be synchronized now, because
     * synchronization is paused. Nothing is sent to the provider. The binding
     * is left waiting, so the scheduled retry catches up once synchronization
     * resumes. A creation-time choice is not applied.
     */
    public function capturePaused(ZoneName $zoneName): void
    {
        $binding = $this->bindings->findByZoneName($zoneName);

        if ($binding === null) {
            return;
        }

        if (!in_array($binding->status, [BindingStatus::Active, BindingStatus::Pending, BindingStatus::Error], true)) {
            return;
        }

        $this->bindings->saveStatus($binding->withStatus(BindingStatus::Pending, self::PAUSED_MESSAGE));
    }

    /**
     * Plesk sends a deletion after the domain is removed. It sends nothing
     * when the domain's DNS service is switched off, and an update when it is
     * switched on. A deletion for a domain that still exists is therefore
     * not a removed domain, and the binding is kept.
     *
     * A renamed domain gets a deletion of its old name and an update of the
     * new one. The binding belongs to the old name and its provider zone,
     * which stays; the new name is not bound.
     *
     * @return ZoneName|null the domain's new name when a rename ended the binding
     */
    public function captureDeleted(ZoneName $zoneName): ?ZoneName
    {
        if ($this->domains->findByZoneName($zoneName) !== null) {
            return null;
        }

        $this->pendingBindings->deleteForZone($zoneName);

        $binding = $this->bindings->findByZoneName($zoneName);

        if ($binding === null) {
            return null;
        }

        $this->bindings->delete($binding);
        $domain = $this->domains->find($binding->domainId);

        return $domain !== null && $domain->name->value !== $zoneName->value ? $domain->name : null;
    }
}
