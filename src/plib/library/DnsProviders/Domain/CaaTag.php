<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use InvalidArgumentException;

enum CaaTag: string
{
    case Issue = 'issue';
    case IssueWild = 'issuewild';
    case Iodef = 'iodef';

    public static function fromString(string $value): self
    {
        $normalized = strtolower(trim($value));
        $tag = self::tryFrom($normalized);

        if ($tag === null) {
            throw new InvalidArgumentException(sprintf('Unsupported CAA tag "%s".', $value));
        }

        return $tag;
    }
}
