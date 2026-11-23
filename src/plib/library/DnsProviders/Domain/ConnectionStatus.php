<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

enum ConnectionStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Error = 'error';
    case Disabled = 'disabled';
}
