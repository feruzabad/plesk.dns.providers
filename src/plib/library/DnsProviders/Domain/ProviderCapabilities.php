<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use PleskExt\DnsProviders\Domain\Exception\UnsupportedRecordOption;
use PleskExt\DnsProviders\Domain\Exception\UnsupportedRecordType;

final readonly class ProviderCapabilities
{
    /**
     * @param list<RecordOptionDefinition> $recordOptions
     */
    public function __construct(
        public ProviderId $providerId,
        public RecordTypeSet $recordTypes,
        public TtlPolicy $ttlPolicy,
        public bool $supportsZoneCreation,
        public bool $supportsZoneImport,
        public array $recordOptions = [],
    ) {
    }

    public function supports(RecordType $type): bool
    {
        return $this->recordTypes->contains($type);
    }

    public function optionFor(string $name, RecordType $type): ?RecordOptionDefinition
    {
        foreach ($this->recordOptions as $definition) {
            if ($definition->name === $name && $definition->appliesTo($type)) {
                return $definition;
            }
        }

        return null;
    }

    public function validateRecord(Record $record): void
    {
        if (!$this->supports($record->type())) {
            throw UnsupportedRecordType::forProvider($record->type(), $this->providerId);
        }

        $this->ttlPolicy->validate($record->ttl);

        foreach ($record->options->all() as $name => $value) {
            $definition = $this->optionFor($name, $record->type());

            if ($definition === null) {
                throw UnsupportedRecordOption::forRecord($name, $record->type());
            }

            $definition->validateValue($value);
        }
    }
}
