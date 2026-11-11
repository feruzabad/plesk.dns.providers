<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

enum BindingStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Error = 'error';
    case Disabled = 'disabled';
    case Deleting = 'deleting';
    case Orphaned = 'orphaned';
}
