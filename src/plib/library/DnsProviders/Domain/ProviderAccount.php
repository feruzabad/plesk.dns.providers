<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class ProviderAccount
{
    public function __construct(
        public ProviderAccountId $id,
        public string $name,
    ) {
        Assertion::notEmpty($name);
        Assertion::maxLength($name, 255);
    }
}
