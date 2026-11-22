<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use DateTimeImmutable;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Port\BindingRepository;
use Throwable;

final readonly class SyncRetry
{
    /**
     * How often a zone that only waits for the provider to activate it is
     * synchronized again, which updates its status. Cloudflare activates a
     * zone some time after its name servers are delegated.
     */
    private const ACTIVATION_CHECK_INTERVAL = '1 hour';

    public function __construct(
        private BindingRepository $bindings,
        private SyncBinding $syncBinding,
    ) {
    }

    public function run(int $limit = 20): int
    {
        $bindings = $this->bindings->listForRetry(
            new DateTimeImmutable('-' . self::ACTIVATION_CHECK_INTERVAL),
            $limit,
        );
        $processed = 0;

        foreach ($bindings as $binding) {
            try {
                $this->syncBinding->syncForZone($binding->zoneName, 'retry');
                $processed++;
            } catch (Throwable $exception) {
                // Keep retrying other zones. Storing the failure also moves
                // the binding behind the others, so a binding that fails
                // every time cannot fill the next run.
                try {
                    $this->bindings->saveStatus($binding->withStatus(
                        BindingStatus::Error,
                        $exception instanceof UserError ? $exception->storedMessage() : $exception->getMessage(),
                    ));
                } catch (Throwable) {
                    // The next run tries again.
                }
            }
        }

        return $processed;
    }
}
