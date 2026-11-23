<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Composition;

use pm_Bootstrap;
use pm_Client;
use pm_Extension;
use pm_Session;
use PleskExt\DnsProviders\Application\AddConnection;
use PleskExt\DnsProviders\Application\BindDomain;
use PleskExt\DnsProviders\Application\CaptureZone;
use PleskExt\DnsProviders\Application\ConfigureBinding;
use PleskExt\DnsProviders\Application\ImportZone;
use PleskExt\DnsProviders\Application\ProviderRegistry;
use PleskExt\DnsProviders\Application\RemoveConnection;
use PleskExt\DnsProviders\Application\RemoveOwnerlessConnections;
use PleskExt\DnsProviders\Application\SyncBinding;
use PleskExt\DnsProviders\Application\SyncRetry;
use PleskExt\DnsProviders\Application\UnbindDomain;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\BindingAuthorization;
use PleskExt\DnsProviders\Domain\ClientId;
use PleskExt\DnsProviders\Domain\ClientType;
use PleskExt\DnsProviders\Extension;
use PleskExt\DnsProviders\Infrastructure\Plesk\DatabaseSchema;
use PleskExt\DnsProviders\Infrastructure\Plesk\DnsBackendRegistration;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskRow;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskBindingRepository;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskClientRepository;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskConnectionRepository;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskCredentialVault;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskDnsZoneRepository;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskDnsZoneWriter;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskDomainRepository;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskPendingBindingRepository;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskProviderOutageRepository;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskRecordProxyRepository;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskSyncRunRepository;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskZoneLock;
use PleskExt\DnsProviders\Provider\Cloudflare\CloudflareProviderFactory;
use Throwable;
use Zend_Db_Adapter_Abstract;

final class PleskServices
{
    public static function db(): Zend_Db_Adapter_Abstract
    {
        pm_Bootstrap::init();

        return pm_Bootstrap::getDbAdapter();
    }

    /**
     * Plesk keeps running the registered DNS backend and the scheduled task
     * of a disabled extension. Both ask here whether to synchronize.
     */
    public static function extensionEnabled(): bool
    {
        try {
            return pm_Extension::getById(Extension::ID)->isActive();
        } catch (Throwable) {
            // Not knowing the state is no reason to stop synchronizing.
            return true;
        }
    }

    public static function schema(): DatabaseSchema
    {
        $schema = new DatabaseSchema(self::db());
        $schema->ensure();

        return $schema;
    }

    public static function dnsBackend(): DnsBackendRegistration
    {
        return DnsBackendRegistration::fromPlesk();
    }

    public static function connections(): PleskConnectionRepository
    {
        return new PleskConnectionRepository(self::db());
    }

    public static function credentials(): PleskCredentialVault
    {
        return new PleskCredentialVault(self::db());
    }

    public static function bindings(): PleskBindingRepository
    {
        return new PleskBindingRepository(self::db());
    }

    public static function clients(): PleskClientRepository
    {
        return new PleskClientRepository(self::db());
    }

    public static function domains(): PleskDomainRepository
    {
        return new PleskDomainRepository(self::db(), self::clients());
    }

    public static function dnsZones(): PleskDnsZoneRepository
    {
        return new PleskDnsZoneRepository(self::db());
    }

    public static function actor(): Actor
    {
        return self::actorOf(pm_Session::getClient());
    }

    /**
     * For code that runs outside the account's web session, such as a
     * background task started by that account.
     */
    public static function actorOf(pm_Client $client): Actor
    {
        $type = match (true) {
            $client->isAdmin() => ClientType::Admin,
            $client->isReseller() => ClientType::Reseller,
            default => ClientType::Customer,
        };
        $canManageDns = $type === ClientType::Admin || ($type === ClientType::Reseller && self::resellerCanManageDns($client->getId()));

        return new Actor(
            ClientId::fromInt($client->getId()),
            $type,
            $canManageDns,
        );
    }

    private static function resellerCanManageDns(int $clientId): bool
    {
        $db = self::db();
        $rows = $db->fetchAll('SELECT perm_id FROM clients WHERE id = ?', [$clientId]);

        if ($rows === [] || !is_array($rows[0])) {
            return false;
        }

        $permission = $db->fetchRow(
            'SELECT value FROM Permissions WHERE id = ? AND permission = ?',
            [PleskRow::int($rows[0], 'perm_id'), 'manage_dns'],
        );

        if (!is_array($permission)) {
            return false;
        }

        return PleskRow::nullableString($permission, 'value') === 'true';
    }

    public static function providers(): ProviderRegistry
    {
        return new ProviderRegistry(new CloudflareProviderFactory());
    }

    public static function addConnection(): AddConnection
    {
        return new AddConnection(self::providers(), self::connections(), self::credentials());
    }

    public static function bindDomain(): BindDomain
    {
        return new BindDomain(
            self::providers(),
            self::connections(),
            self::credentials(),
            self::bindings(),
            self::domains(),
            self::clients(),
            new BindingAuthorization(),
            self::pendingBindings(),
            self::dnsZones(),
        );
    }

    public static function syncBinding(): SyncBinding
    {
        return new SyncBinding(
            self::providers(),
            self::connections(),
            self::credentials(),
            self::bindings(),
            self::domains(),
            self::clients(),
            self::dnsZones(),
            new BindingAuthorization(),
            new PleskZoneLock(self::db()),
            self::syncRuns(),
            self::recordProxy(),
            new PleskProviderOutageRepository(),
        );
    }

    public static function importZone(): ImportZone
    {
        return new ImportZone(
            self::providers(),
            self::connections(),
            self::credentials(),
            self::bindings(),
            self::domains(),
            self::clients(),
            self::dnsZones(),
            new PleskDnsZoneWriter(),
            new BindingAuthorization(),
            self::bindDomain(),
            self::syncBinding(),
            self::recordProxy(),
        );
    }

    public static function recordProxy(): PleskRecordProxyRepository
    {
        return new PleskRecordProxyRepository(self::db());
    }

    public static function syncRuns(): PleskSyncRunRepository
    {
        return new PleskSyncRunRepository(self::db());
    }

    public static function syncRetry(): SyncRetry
    {
        return new SyncRetry(
            self::bindings(),
            self::syncBinding(),
            self::connections(),
            new PleskProviderOutageRepository(),
        );
    }

    public static function removeOwnerlessConnections(): RemoveOwnerlessConnections
    {
        return new RemoveOwnerlessConnections(
            self::clients(),
            self::connections(),
            self::credentials(),
            self::bindings(),
        );
    }

    public static function removeConnection(): RemoveConnection
    {
        return new RemoveConnection(
            self::connections(),
            self::credentials(),
            self::bindings(),
            self::pendingBindings(),
        );
    }

    public static function configureBinding(): ConfigureBinding
    {
        return new ConfigureBinding(self::bindings(), self::dnsZones(), self::recordProxy());
    }

    public static function unbindDomain(): UnbindDomain
    {
        return new UnbindDomain(self::bindings(), self::providers(), self::connections(), self::credentials());
    }

    public static function pendingBindings(): PleskPendingBindingRepository
    {
        return new PleskPendingBindingRepository(self::db());
    }

    public static function captureZone(): CaptureZone
    {
        return new CaptureZone(
            self::domains(),
            self::clients(),
            self::bindings(),
            self::pendingBindings(),
            self::bindDomain(),
            self::syncBinding(),
        );
    }
}
