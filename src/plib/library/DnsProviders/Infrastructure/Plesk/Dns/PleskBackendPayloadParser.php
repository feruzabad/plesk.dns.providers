<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

use Closure;
use InvalidArgumentException;
use JsonException;
use Throwable;
use ValueError;

final class PleskBackendPayloadParser
{
    /**
     * One payload can carry several zones. A command that cannot be read is
     * skipped, so that it does not keep the others from being handled.
     *
     * @param (Closure(Throwable): void)|null $onSkipped told about every skipped command
     * @throws JsonException
     */
    public function parse(string $json, ?Closure $onSkipped = null): PleskBackendPayload
    {
        if (trim($json) === '') {
            return new PleskBackendPayload();
        }

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Plesk DNS backend payload must be a JSON array.');
        }

        $commands = [];

        foreach ($decoded as $rawCommand) {
            try {
                if (!is_array($rawCommand)) {
                    throw new InvalidArgumentException('Plesk DNS backend command must be a JSON object.');
                }

                $commands[] = $this->parseCommand($rawCommand);
            } catch (InvalidArgumentException|ValueError $exception) {
                // ValueError: a command type this version does not know.
                if ($onSkipped !== null) {
                    $onSkipped($exception);
                }
            }
        }

        return new PleskBackendPayload(...$commands);
    }

    /**
     * @param array<array-key, mixed> $rawCommand
     */
    private function parseCommand(array $rawCommand): PleskBackendCommand
    {
        $type = PleskCommandType::from(PleskPayload::string($rawCommand, 'command'));

        return match ($type) {
            PleskCommandType::Create,
            PleskCommandType::Update,
            PleskCommandType::Delete => new PleskBackendCommand(
                $type,
                PleskZonePayload::fromArray(PleskPayload::array($rawCommand, 'zone')),
                null,
            ),
            PleskCommandType::CreatePtrs,
            PleskCommandType::DeletePtrs => new PleskBackendCommand(
                $type,
                null,
                PleskPtrPayload::fromArray(PleskPayload::array($rawCommand, 'ptr')),
            ),
        };
    }
}
