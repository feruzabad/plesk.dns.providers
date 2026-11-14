<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk;

use pm_Bootstrap;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes to Plesk's panel log.
 *
 * Plesk registers its logger under the global PSR-3 interface name. The
 * release package keeps that name unprefixed and ships no psr/log of its own,
 * so the lookup finds Plesk's logger and Plesk's interface.
 */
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
