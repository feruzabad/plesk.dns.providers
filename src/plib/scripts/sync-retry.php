<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Composition\PleskServices;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskLogger;

try {
    PleskServices::schema();
} catch (Throwable $exception) {
    PleskLogger::error($exception->getMessage());

    exit(0);
}

// Safety net for the account-removal event listener.
try {
    PleskServices::removeOwnerlessConnections()->run();
} catch (Throwable $exception) {
    PleskLogger::error('Connection cleanup failed: ' . $exception->getMessage());
}

// A binding that keeps failing records a run every five minutes.
try {
    PleskServices::syncRuns()->prune(new DateTimeImmutable('-30 days'), 100);
} catch (Throwable $exception) {
    PleskLogger::error('Synchronization history cleanup failed: ' . $exception->getMessage());
}

if (!PleskServices::extensionEnabled()) {
    // A disabled extension does not synchronize.
    exit(0);
}

try {
    PleskServices::syncRetry()->run();
} catch (Throwable $exception) {
    PleskLogger::error($exception->getMessage());
}

exit(0);
