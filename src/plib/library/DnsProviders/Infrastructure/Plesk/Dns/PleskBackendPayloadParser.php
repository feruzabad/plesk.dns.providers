<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

use InvalidArgumentException;
use JsonException;

final class PleskBackendPayloadParser
{
    /**
     * @throws JsonException
     */
    public function parse(string $json): PleskBackendPayload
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
            if (!is_array($rawCommand)) {
                throw new InvalidArgumentException('Plesk DNS backend command must be a JSON object.');
            }

            $commands[] = $this->parseCommand($rawCommand);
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
