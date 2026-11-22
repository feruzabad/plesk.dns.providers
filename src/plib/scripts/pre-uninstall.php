<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Composition\PleskServices;
use PleskExt\DnsProviders\Extension;
use PleskExt\DnsProviders\Infrastructure\Plesk\DatabaseSchema;
use PleskExt\DnsProviders\Infrastructure\Plesk\DnsBackendRegistration;
use PleskExt\DnsProviders\Infrastructure\Plesk\Repository\PleskProviderOutageRepository;

try {
    pm_Context::init(Extension::ID);
    $taskId = pm_Settings::get('retry_task_id');

    if ($taskId !== null && $taskId !== '') {
        try {
            $task = pm_Scheduler::getInstance()->getTaskById($taskId);
            pm_Scheduler::getInstance()->removeTask($task);
        } catch (Throwable) {
            // The task may already be gone.
        }

        pm_Settings::set('retry_task_id', '');
    }

    pm_Settings::clean(PleskProviderOutageRepository::SETTING_PREFIX);
} catch (Throwable) {
    // Continue with DNS backend cleanup.
}

try {
    // A running import must not outlive the extension's code.
    (new pm_LongTask_Manager())->cancelAllTasks();
} catch (Throwable) {
    // Continue with DNS backend cleanup.
}

$registration = DnsBackendRegistration::fromPlesk();

if ($registration->isOwnedBy(Extension::ID)) {
    $registration->disable();
}

try {
    // Connections, encrypted credentials, bindings, and history are removed
    // with the extension. Provider zones are not touched.
    (new DatabaseSchema(PleskServices::db()))->drop();
} catch (Throwable) {
    // Uninstalling must not fail because of leftover tables.
}

exit(0);
