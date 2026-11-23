<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application;

use DateTimeImmutable;
use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Port\BindingRepository;
use PleskExt\DnsProviders\Port\ConnectionRepository;
use PleskExt\DnsProviders\Port\ProviderOutageRepository;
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
        private ConnectionRepository $connections,
        private ProviderOutageRepository $outages,
    ) {
    }

    public function run(int $limit = 20): int
    {
        // Whole seconds, as an outage is noted.
        $started = new DateTimeImmutable('@' . time());
        $bindings = $this->bindings->listForRetry(
            new DateTimeImmutable('-' . self::ACTIVATION_CHECK_INTERVAL),
            $limit,
        );
        $processed = 0;
        /** @var array<string, true> $unreachable providers this run found unreachable */
        $unreachable = [];

        foreach ($bindings as $binding) {
            $provider = $this->providerOf($binding);

            // Each further attempt would wait for the connection timeout
            // again. The other bindings of that provider wait for the next run.
            if ($provider !== null && array_key_exists($provider->value, $unreachable)) {
                continue;
            }

            if ($this->retry($binding)) {
                $processed++;
            }

            if ($provider !== null && $this->foundUnreachableSince($provider, $started)) {
                $unreachable[$provider->value] = true;
            }
        }

        return $processed;
    }

    /**
     * @return bool whether the binding was synchronized
     */
    private function retry(DomainBinding $binding): bool
    {
        try {
            $this->syncBinding->syncForZone($binding->zoneName, 'retry');

            return true;
        } catch (Throwable $exception) {
            // Keep retrying other zones. Storing the failure also moves the
            // binding behind the others, so a binding that fails every time
            // cannot fill the next run.
            try {
                $this->bindings->saveStatus($binding->withStatus(
                    BindingStatus::Error,
                    $exception instanceof UserError ? $exception->storedMessage() : $exception->getMessage(),
                ));
            } catch (Throwable) {
                // The next run tries again.
            }

            return false;
        }
    }

    private function providerOf(DomainBinding $binding): ?ProviderId
    {
        try {
            return $this->connections->find($binding->connectionId)?->providerId;
        } catch (Throwable) {
            return null;
        }
    }

    private function foundUnreachableSince(ProviderId $provider, DateTimeImmutable $since): bool
    {
        $last = $this->outages->lastRecorded($provider);

        return $last !== null && $last >= $since;
    }
}
