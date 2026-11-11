<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

enum ZoneStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Moved = 'moved';
    case Deleted = 'deleted';
    case Error = 'error';
}
