<?php

declare(strict_types=1);

/**
 * Plesk's global event listener contract. It is not part of plesk/pm-api-stubs;
 * this declaration exists for static analysis only and is never loaded.
 */
interface EventListener
{
    /**
     * @return list<string>
     */
    public function filterActions();

    /**
     * @param string $objectType
     * @param int|string $objectId
     * @param string $action
     * @param array<array-key, mixed> $oldValues
     * @param array<array-key, mixed> $newValues
     * @return void
     */
    public function handleEvent($objectType, $objectId, $action, $oldValues, $newValues);
}
