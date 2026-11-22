<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Repository;

use DateTimeImmutable;
use PleskExt\DnsProviders\Domain\ProviderId;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskLogger;
use PleskExt\DnsProviders\Port\ProviderOutageRepository;
use pm_Settings;
use Throwable;

/**
 * Keeps the time of the last outage per provider in the extension's
 * settings, as a Unix timestamp.
 *
 * Every synchronization reads or writes it. When the settings cannot be used,
 * the synchronization goes on as if no outage were known; a DNS change then
 * waits for the provider as it did before outages were noted.
 */
final class PleskProviderOutageRepository implements ProviderOutageRepository
{
    public const SETTING_PREFIX = 'provider_unreachable_';

    public function record(ProviderId $providerId, DateTimeImmutable $at): void
    {
        try {
            pm_Settings::set(self::SETTING_PREFIX . $providerId->value, (string) $at->getTimestamp());
        } catch (Throwable $exception) {
            PleskLogger::error('The provider outage could not be noted: ' . $exception->getMessage());
        }
    }

    public function lastRecorded(ProviderId $providerId): ?DateTimeImmutable
    {
        try {
            $value = pm_Settings::get(self::SETTING_PREFIX . $providerId->value);
        } catch (Throwable $exception) {
            PleskLogger::error('The provider outage could not be read: ' . $exception->getMessage());

            return null;
        }

        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }

        return (new DateTimeImmutable())->setTimestamp((int) $value);
    }

    public function clear(ProviderId $providerId): void
    {
        // Every synchronization that reaches the provider ends an outage;
        // the setting is written only when one was noted.
        if ($this->lastRecorded($providerId) === null) {
            return;
        }

        try {
            pm_Settings::set(self::SETTING_PREFIX . $providerId->value, null);
        } catch (Throwable $exception) {
            PleskLogger::error('The provider outage could not be cleared: ' . $exception->getMessage());
        }
    }
}
