<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

final class Modules_DnsProviders_LongTasks extends pm_Hook_LongTasks
{
    /**
     * @return list<pm_LongTask_Task>
     */
    public function getLongTasks(): array
    {
        return [new Modules_DnsProviders_Task_ImportZone()];
    }
}
