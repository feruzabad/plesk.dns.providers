<?php

declare(strict_types=1);

require_once __DIR__ . '/../autoload.php';

use PleskExt\DnsProviders\Composition\PleskServices;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskLogger;

/**
 * Imports a provider zone in the background.
 *
 * Plesk takes about a second per written record, so a zone of ordinary size
 * does not fit into a web request. The account that started the import is
 * resolved again when the task runs, and the use case authorizes it again.
 */
final class Modules_DnsProviders_Task_ImportZone extends pm_LongTask_Task
{
    public const PARAM_CLIENT_ID = 'client_id';
    public const PARAM_DOMAIN_ID = 'domain_id';
    public const PARAM_DOMAIN_NAME = 'domain_name';
    public const PARAM_CONNECTION_ID = 'connection_id';
    public const PARAM_PROXY = 'proxy_web_records';

    private const PARAM_MESSAGE = 'message';
    private const PARAM_FAILURE = 'failure';

    /** @var bool */
    public $trackProgress = true;

    public function run(): void
    {
        try {
            $this->setParam(self::PARAM_MESSAGE, $this->import());
        } catch (Throwable $exception) {
            // Plesk shows the exception below the status message, so the
            // reason is kept apart from it for the extension's own pages.
            $this->setParam(self::PARAM_FAILURE, $exception->getMessage());
            PleskLogger::error(sprintf(
                'Import of the zone "%s" failed: %s',
                $this->stringParam(self::PARAM_DOMAIN_NAME),
                $exception->getMessage(),
            ));

            throw new pm_Exception($exception->getMessage());
        }
    }

    /**
     * @return string
     */
    public function statusMessage()
    {
        $message = $this->getParam(self::PARAM_MESSAGE);

        if (is_string($message) && $message !== '') {
            return $message;
        }

        $domain = $this->stringParam(self::PARAM_DOMAIN_NAME);

        return match ($this->getStatus()) {
            self::STATUS_ERROR => sprintf('The DNS zone of %s was not imported.', $domain),
            self::STATUS_DONE => sprintf('The DNS zone of %s was imported.', $domain),
            default => sprintf('Importing the DNS zone of %s from the provider', $domain),
        };
    }

    /**
     * Why the import did not bind the domain; empty unless the task failed.
     */
    public function failureReason(): string
    {
        return $this->stringParam(self::PARAM_FAILURE);
    }

    public function getDescription(): string
    {
        return sprintf('Import the DNS zone of %s from the provider', $this->stringParam(self::PARAM_DOMAIN_NAME));
    }

    /**
     * @return string the message shown when the task is done
     */
    private function import(): string
    {
        PleskServices::schema();

        $domain = $this->stringParam(self::PARAM_DOMAIN_NAME);
        $result = PleskServices::importZone()->import(
            PleskServices::actorOf(pm_Client::getByClientId($this->intParam(self::PARAM_CLIENT_ID))),
            DomainId::fromInt($this->intParam(self::PARAM_DOMAIN_ID)),
            ConnectionId::fromString($this->stringParam(self::PARAM_CONNECTION_ID)),
            in_array($this->getParam(self::PARAM_PROXY), [true, 1, '1'], true),
            function (int $done, int $total): void {
                // The last percent is kept for the bind and the first
                // synchronization.
                $this->updateProgress(min(99, intdiv($done * 100, max(1, $total))));
            },
        );

        if ($result->binding === null) {
            throw new RuntimeException(sprintf(
                'The DNS zone of %s was not bound: Plesk could not reproduce %d record(s) of the provider zone. '
                . 'Nothing was changed at the provider.%s Open the import preview again to see the remaining differences.',
                $domain,
                count($result->remaining->toAdd) + count($result->remaining->toRemove),
                $result->failures === [] ? '' : ' First error: ' . $result->failures[0]->reason,
            ));
        }

        if ($result->binding->status === BindingStatus::Error) {
            return sprintf(
                'The DNS zone of %s was imported and the domain is bound, but the first synchronization failed: %s',
                $domain,
                $result->binding->lastError ?? 'unknown error',
            );
        }

        return sprintf(
            'The DNS zone of %s was imported (%d record(s) added to Plesk, %d removed) and the domain is bound.',
            $domain,
            $result->added,
            $result->removed,
        );
    }

    private function stringParam(string $name): string
    {
        $value = $this->getParam($name);

        return is_string($value) ? $value : '';
    }

    private function intParam(string $name): int
    {
        $value = $this->getParam($name);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new RuntimeException(sprintf('The import task has no valid "%s".', $name));
    }
}
