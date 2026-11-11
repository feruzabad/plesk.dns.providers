<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Extension;
use PleskExt\DnsProviders\Infrastructure\Plesk\DnsBackendRegistration;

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

exit(0);
