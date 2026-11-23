<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class ZoneImportResult
{
    /**
     * @param ZoneImportPlan $remaining what still differs after writing the panel zone
     * @param list<RecordFailure> $failures records the panel refused
     */
    public function __construct(
        public ?DomainBinding $binding,
        public ZoneImportPlan $remaining,
        public array $failures,
        public int $added,
        public int $removed,
    ) {
    }

    public function isBound(): bool
    {
        return $this->binding !== null;
    }
}
