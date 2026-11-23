<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskBackendPayloadParser;
use PleskExt\DnsProviders\Infrastructure\Plesk\Dns\PleskCommandType;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskLogger;
use PleskExt\DnsProviders\Composition\PleskServices;

$input = stream_get_contents(STDIN);

// The text of a failure for the panel log: the extension's own messages are
// translated, other failures keep their text.
$messageOf = static function (Throwable $exception): string {
    if (!$exception instanceof UserError) {
        return $exception->getMessage();
    }

    try {
        return pm_Locale::lmsg($exception->messageKey, $exception->parameters);
    } catch (Throwable) {
        return $exception->messageKey;
    }
};

try {
    PleskServices::schema();
    $payload = (new PleskBackendPayloadParser())->parse(
        $input === false ? '' : $input,
        static function (Throwable $exception): void {
            PleskLogger::error('A DNS backend command was skipped: ' . $exception->getMessage());
        },
    );
    $capture = PleskServices::captureZone();
    $enabled = PleskServices::extensionEnabled();

    foreach ($payload as $command) {
        if ($command->zone === null) {
            continue;
        }

        // One payload can carry several zones. A failure in one of them must
        // not keep the others from being handled.
        try {
            if ($command->type === PleskCommandType::Delete) {
                $renamedTo = $capture->captureDeleted($command->zone->name);

                // Plesk's panel log keeps errors only by default, so the end
                // of a binding is written as one.
                if ($renamedTo !== null) {
                    PleskLogger::error(pm_Locale::lmsg('logBindingEndedByRename', [
                        'old' => $command->zone->name->value,
                        'new' => $renamedTo->value,
                    ]));
                }

                continue;
            }

            if (!$enabled) {
                // A disabled extension does not synchronize. The change is
                // noted and synchronized by the retry task after the
                // extension is enabled again.
                $capture->capturePaused($command->zone->name);
                continue;
            }

            $capture->capture($command->zone->name);
        } catch (Throwable $exception) {
            PleskLogger::error($command->zone->name->value . ': ' . $messageOf($exception));
        }
    }
} catch (Throwable $exception) {
    PleskLogger::error($messageOf($exception));
}

exit(0);
