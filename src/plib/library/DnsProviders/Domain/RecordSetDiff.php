<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

/**
 * What has to change in a current record set to make it equal a desired one.
 *
 * Records are matched by identity (type, name, value). A matched record whose
 * TTL or options differ is an update.
 */
final readonly class RecordSetDiff
{
    /**
     * @param list<Record> $toCreate desired records missing from the current set
     * @param list<Record> $toUpdate desired records present with another TTL or other options
     * @param list<Record> $toDelete current records that are not desired
     */
    private function __construct(
        public array $toCreate,
        public array $toUpdate,
        public array $toDelete,
        public int $unchanged,
    ) {
    }

    public static function between(RecordSet $desired, RecordSet $current): self
    {
        $currentByIdentity = $current->indexed();
        $toCreate = [];
        $toUpdate = [];
        $unchanged = 0;

        foreach ($desired->indexed() as $identity => $record) {
            if (!array_key_exists($identity, $currentByIdentity)) {
                $toCreate[] = $record;
                continue;
            }

            if ($currentByIdentity[$identity]->fingerprint() === $record->fingerprint()) {
                $unchanged++;
            } else {
                $toUpdate[] = $record;
            }

            unset($currentByIdentity[$identity]);
        }

        return new self($toCreate, $toUpdate, array_values($currentByIdentity), $unchanged);
    }

    public function isEmpty(): bool
    {
        return $this->toCreate === [] && $this->toUpdate === [] && $this->toDelete === [];
    }
}
