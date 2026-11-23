<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Composition\PleskServices;
use PleskExt\DnsProviders\Extension;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskLogger;

try {
    pm_Context::init(Extension::ID);
    PleskServices::schema();

    $existingId = pm_Settings::get('retry_task_id');
    $taskExists = false;

    if (is_string($existingId) && $existingId !== '') {
        try {
            pm_Scheduler::getInstance()->getTaskById($existingId);
            $taskExists = true;
        } catch (Throwable) {
            $taskExists = false;
        }
    }

    if (!$taskExists) {
        $task = new pm_Scheduler_Task();
        $task->setSchedule([
            'minute' => '0,4,9,14,19,24,29,34,39,44,49,54,59',
            'hour' => '*',
            'dom' => '*',
            'month' => '*',
            'dow' => '*',
        ]);
        $task->setCmd('sync-retry.php');
        pm_Scheduler::getInstance()->putTask($task);
        pm_Settings::set('retry_task_id', $task->getId());
    }
} catch (Throwable $exception) {
    PleskLogger::error('DNS Providers post-install: ' . $exception->getMessage());
}

exit(0);
