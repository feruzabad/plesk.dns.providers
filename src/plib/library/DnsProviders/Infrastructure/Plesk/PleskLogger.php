<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk;

use pm_Bootstrap;
use Psr\Log\LoggerInterface;
use Throwable;

final class PleskLogger
{
    public static function error(string $message): void
    {
        try {
            $logger = pm_Bootstrap::getContainer()->get(LoggerInterface::class);

            if ($logger instanceof LoggerInterface) {
                $logger->error($message);

                return;
            }
        } catch (Throwable) {
            // Fall through to the PHP error log.
        }

        error_log('dns-providers: ' . $message);
    }
}
