<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

/**
 * What a synchronization would do to a provider zone, record by record.
 */
final readonly class RecordPlan
{
    /**
     * @param list<Record> $creates desired records the provider does not have
     * @param list<RecordUpdate> $updates provider records written over
     * @param list<Record> $deletions provider records Plesk does not have
     * @param int $unchanged desired records the provider already has
     * @param RecordFailureCollection $failures desired records the provider would refuse
     * @param list<KeptRecord> $kept provider records the synchronization leaves alone
     * @param UnsupportedRecordCollection $unsupported provider records the extension cannot
     *                                                 read; they are left alone
     * @param UnsupportedRecordCollection $unreadable records of the panel zone that
     *                                                could not be read
     */
    public function __construct(
        public array $creates,
        public array $updates,
        public array $deletions,
        public int $unchanged,
        public RecordFailureCollection $failures,
        public array $kept = [],
        public UnsupportedRecordCollection $unsupported = new UnsupportedRecordCollection(),
        public UnsupportedRecordCollection $unreadable = new UnsupportedRecordCollection(),
    ) {
        Assertion::min($unchanged, 0);
    }

    public static function empty(): self
    {
        return new self([], [], [], 0, new RecordFailureCollection());
    }

    public function withUnreadable(UnsupportedRecordCollection $unreadable): self
    {
        return new self(
            $this->creates,
            $this->updates,
            $this->deletions,
            $this->unchanged,
            $this->failures,
            $this->kept,
            $this->unsupported,
            $unreadable,
        );
    }

    /**
     * Provider records whose value would be deleted or changed. Rewriting
     * the notation of a value replaces nothing.
     */
    public function replacedCount(): int
    {
        $changed = array_filter($this->updates, static fn (RecordUpdate $update): bool => !$update->formatOnly);

        return count($changed) + count($this->deletions);
    }

    /**
     * Whether a synchronization would write nothing.
     */
    public function isInSync(): bool
    {
        return $this->creates === [] && $this->updates === [] && $this->deletions === [];
    }
}
