<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;
use DateTimeImmutable;

final readonly class SyncRun
{
    public function __construct(
        public int $id,
        public ?BindingId $bindingId,
        public DomainId $domainId,
        public string $trigger,
        public string $status,
        public int $created,
        public int $updated,
        public int $deleted,
        public int $unchanged,
        public int $failures,
        public ?string $error,
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $finishedAt,
    ) {
        Assertion::greaterThan($id, 0);
        Assertion::regex($trigger, '/^[a-z][a-z0-9_-]{0,31}$/');
        Assertion::notEmpty($status);
        Assertion::min($created, 0);
        Assertion::min($updated, 0);
        Assertion::min($deleted, 0);
        Assertion::min($unchanged, 0);
        Assertion::min($failures, 0);
    }
}
