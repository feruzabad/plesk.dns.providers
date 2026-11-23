<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class ApplyResult
{
    /**
     * @param RecordFailureCollection $failures desired records the provider did not accept
     * @param UnsupportedRecordCollection $unreadable records of the panel zone that
     *                                                could not be read, and so could
     *                                                not be synchronized
     */
    public function __construct(
        public int $created,
        public int $updated,
        public int $deleted,
        public int $unchanged,
        public RecordFailureCollection $failures,
        public UnsupportedRecordCollection $unreadable = new UnsupportedRecordCollection(),
    ) {
        Assertion::min($created, 0);
        Assertion::min($updated, 0);
        Assertion::min($deleted, 0);
        Assertion::min($unchanged, 0);
    }

    public static function empty(): self
    {
        return new self(0, 0, 0, 0, new RecordFailureCollection());
    }

    public function withUnreadable(UnsupportedRecordCollection $unreadable): self
    {
        return new self($this->created, $this->updated, $this->deleted, $this->unchanged, $this->failures, $unreadable);
    }

    public function hasFailures(): bool
    {
        return $this->failureCount() > 0;
    }

    public function failureCount(): int
    {
        return count($this->failures) + count($this->unreadable);
    }
}
