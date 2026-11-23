<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

enum PleskCommandType: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    case CreatePtrs = 'createPTRs';
    case DeletePtrs = 'deletePTRs';
}
