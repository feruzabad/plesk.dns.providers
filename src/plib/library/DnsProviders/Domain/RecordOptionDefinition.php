<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;
use InvalidArgumentException;

final readonly class RecordOptionDefinition
{
    public function __construct(
        public string $name,
        public string $label,
        public RecordOptionType $type,
        public bool|int|string $defaultValue,
        public RecordTypeSet $appliesTo,
    ) {
        Assertion::regex($name, '/^[a-z][a-z0-9_]*$/');
        Assertion::notEmpty($label);

        match ($type) {
            RecordOptionType::BOOL => Assertion::boolean($defaultValue),
            RecordOptionType::INT => Assertion::integer($defaultValue),
            RecordOptionType::STRING => Assertion::string($defaultValue),
        };
    }

    public function appliesTo(RecordType $type): bool
    {
        return $this->appliesTo->contains($type);
    }

    public function validateValue(bool|int|string $value): void
    {
        $valid = match ($this->type) {
            RecordOptionType::BOOL => is_bool($value),
            RecordOptionType::INT => is_int($value),
            RecordOptionType::STRING => is_string($value),
        };

        if (!$valid) {
            throw new InvalidArgumentException(sprintf('Record option "%s" has an invalid value type.', $this->name));
        }
    }
}
