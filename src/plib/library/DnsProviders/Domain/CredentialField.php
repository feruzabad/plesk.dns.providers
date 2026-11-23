<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class CredentialField
{
    public function __construct(
        public string $key,
        public string $label,
        public CredentialFieldType $type,
        public bool $required,
        public string $help = '',
    ) {
        Assertion::regex($key, '/^[a-z][a-z0-9_]*$/');
        Assertion::notEmpty($label);
        Assertion::maxLength($label, 255);
        Assertion::maxLength($help, 2000);
    }
}
