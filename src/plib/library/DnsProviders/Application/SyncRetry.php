<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Port\BindingRepository;

final readonly class SyncRetry
{
    public function __construct(
        private BindingRepository $bindings,
        private SyncBinding $syncBinding,
    ) {
    }

    public function run(int $limit = 20): int
    {
        $bindings = $this->bindings->listByStatuses(
            [BindingStatus::Error, BindingStatus::Pending],
            $limit,
        );
        $processed = 0;

        foreach ($bindings as $binding) {
            try {
                $this->syncBinding->syncForZone($binding->zoneName, 'retry');
                $processed++;
            } catch (\Throwable) {
                // Keep retrying other zones; the binding records the failure.
            }
        }

        return $processed;
    }
}
