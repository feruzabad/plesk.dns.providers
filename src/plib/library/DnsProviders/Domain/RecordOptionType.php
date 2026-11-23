<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

enum RecordOptionType
{
    case BOOL;
    case INT;
    case STRING;
}
