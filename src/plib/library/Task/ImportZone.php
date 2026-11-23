<?php

declare(strict_types=1);

require_once __DIR__ . '/../autoload.php';

use PleskExt\DnsProviders\Application\Exception\UserError;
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
            $reason = $exception instanceof UserError
                ? pm_Locale::lmsg($exception->messageKey, $exception->parameters)
                : $exception->getMessage();
            $this->setParam(self::PARAM_FAILURE, $reason);
            PleskLogger::error(sprintf(
                'Import of the zone "%s" failed: %s',
                $this->stringParam(self::PARAM_DOMAIN_NAME),
                $reason,
            ));

            throw new pm_Exception($reason);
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

        return pm_Locale::lmsg(match ($this->getStatus()) {
            self::STATUS_ERROR => 'taskImportFailed',
            self::STATUS_DONE => 'taskImportDone',
            default => 'taskImportRunning',
        }, ['domain' => $domain]);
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
        return pm_Locale::lmsg('taskImportDescription', ['domain' => $this->stringParam(self::PARAM_DOMAIN_NAME)]);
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
            $count = count($result->remaining->toAdd) + count($result->remaining->toRemove);

            throw new RuntimeException($result->failures === []
                ? pm_Locale::lmsg('taskImportNotBound', ['domain' => $domain, 'count' => $count])
                : pm_Locale::lmsg('taskImportNotBoundFirstError', [
                    'domain' => $domain,
                    'count' => $count,
                    'error' => $result->failures[0]->reason,
                ]));
        }

        if ($result->binding->status === BindingStatus::Error) {
            return pm_Locale::lmsg('taskImportBoundSyncFailed', [
                'domain' => $domain,
                'error' => $this->storedMessage($result->binding->lastError ?? ''),
            ]);
        }

        return pm_Locale::lmsg('taskImportBound', [
            'domain' => $domain,
            'added' => $result->added,
            'removed' => $result->removed,
        ]);
    }

    private function storedMessage(string $text): string
    {
        $key = UserError::storedKey($text);

        return $key === null ? $text : pm_Locale::lmsg($key);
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
