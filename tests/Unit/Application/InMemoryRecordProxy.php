<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use PleskExt\DnsProviders\Domain\BindingId;
use PleskExt\DnsProviders\Port\RecordProxyRepository;

final class InMemoryRecordProxy implements RecordProxyRepository
{
    /** @var array<int, array<string, bool>> */
    public array $stored = [];

    public function choices(BindingId $bindingId): array
    {
        return $this->stored[$bindingId->value] ?? [];
    }

    public function replace(BindingId $bindingId, array $choices): void
    {
        $this->stored[$bindingId->value] = $choices;
    }
}
