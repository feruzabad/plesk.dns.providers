<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\ApplyResult;
use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\SyncRunCollection;

interface SyncRunRepository
{
    public function record(
        DomainId $domainId,
        ?BindingId $bindingId,
        string $trigger,
        string $status,
        ApplyResult $result,
        ?string $error,
    ): void;

    public function listByDomain(DomainId $domainId, int $limit = 10): SyncRunCollection;
}
