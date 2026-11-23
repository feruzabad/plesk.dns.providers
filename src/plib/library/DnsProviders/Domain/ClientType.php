<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

enum ClientType: string
{
    case Admin = 'admin';
    case Reseller = 'reseller';
    case Customer = 'client';
}
