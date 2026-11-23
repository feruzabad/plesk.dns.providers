<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

enum CredentialFieldType: string
{
    case Text = 'text';
    case Secret = 'secret';
}
