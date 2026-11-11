<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

enum IpVersion
{
    case V4;
    case V6;
}
