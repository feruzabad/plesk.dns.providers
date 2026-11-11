<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

final readonly class PleskBackendCommand
{
    public function __construct(
        public PleskCommandType $type,
        public ?PleskZonePayload $zone,
        public ?PleskPtrPayload $ptr,
    ) {
    }
}
