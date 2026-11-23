<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

enum BindingMode: string
{
    case Export = 'export';
    case Import = 'import';
}
