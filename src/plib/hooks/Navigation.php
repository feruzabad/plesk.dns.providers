<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Extension;
use PleskExt\DnsProviders\Composition\PleskServices;

final class Modules_DnsProviders_Navigation extends pm_Hook_Navigation
{
    /**
     * @return array<int, array<string, string>>
     */
    public function getNavigation(): array
    {
        if (!PleskServices::actor()->canAccessExtension()) {
            return [];
        }

        return [
            [
                'controller' => 'index',
                'action' => 'index',
                'label' => pm_Locale::lmsg('title'),
            ],
        ];
    }
}
