<?php

declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

use PleskExt\DnsProviders\Composition\PleskServices;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskLogger;

/**
 * Plesk loads this file from `plib/library/EventListener.php`; a listener
 * placed in `plib/hooks/` is never called.
 */
final class Modules_DnsProviders_EventListener implements EventListener
{
    /**
     * @return list<string>
     */
    public function filterActions()
    {
        // Converting a reseller to a customer fires no delete event; Plesk
        // reports it as `client_update`.
        return ['reseller_delete', 'client_delete', 'client_update'];
    }

    /**
     * @param string $objectType
     * @param int|string $objectId
     * @param string $action
     * @param array<array-key, mixed> $oldValues
     * @param array<array-key, mixed> $newValues
     */
    public function handleEvent($objectType, $objectId, $action, $oldValues, $newValues): void
    {
        try {
            PleskServices::schema();
            PleskServices::removeOwnerlessConnections()->run();
        } catch (Throwable $exception) {
            // Account removal in Plesk must never fail because of this
            // extension; the scheduled task repeats the cleanup.
            PleskLogger::error('Connection cleanup after account removal failed: ' . $exception->getMessage());
        }
    }
}

return new Modules_DnsProviders_EventListener();
