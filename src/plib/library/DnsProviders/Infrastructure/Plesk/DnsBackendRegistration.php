<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk;

use pm_ApiCli;
use pm_Bootstrap;
use Zend_Db_Adapter_Abstract;

final readonly class DnsBackendRegistration
{
    private const SECTION = 'dnsConnector';
    private const ACTIVE_NAME = 'custom';
    private const SCRIPT_NAME = 'custom_script';
    private const EXTENSION_COMMAND = '/usr/local/psa/bin/extension --exec %s dns-backend.php';

    public function __construct(
        private Zend_Db_Adapter_Abstract $db,
    ) {
    }

    public static function fromPlesk(): self
    {
        pm_Bootstrap::init();

        return new self(pm_Bootstrap::getDbAdapter());
    }

    /**
     * The command Plesk runs for this extension's backend.
     */
    public static function commandFor(string $extensionId): string
    {
        return sprintf(self::EXTENSION_COMMAND, $extensionId);
    }

    public function isCustomActive(): bool
    {
        return $this->value(self::ACTIVE_NAME) === 'true';
    }

    public function isOwnedBy(string $extensionId): bool
    {
        if (!$this->isCustomActive()) {
            return false;
        }

        $script = $this->value(self::SCRIPT_NAME);

        return $script !== '' && str_contains($script, '--exec ' . $extensionId . ' ');
    }

    public function activeScript(): string
    {
        return $this->isCustomActive() ? $this->value(self::SCRIPT_NAME) : '';
    }

    public function enable(string $script): void
    {
        pm_ApiCli::call('server_dns', ['--enable-custom-backend', $script]);
    }

    public function enableFor(string $extensionId): void
    {
        $this->enable(self::commandFor($extensionId));
    }

    public function disable(): void
    {
        pm_ApiCli::call('server_dns', ['--disable-custom-backend']);
    }

    private function value(string $name): string
    {
        $rows = $this->db->fetchAll(
            'SELECT value FROM ServiceNodeConfiguration WHERE section = ? AND name = ?',
            [self::SECTION, $name],
        );

        if ($rows === []) {
            return '';
        }

        $row = $rows[0];

        if (!is_array($row)) {
            return '';
        }

        $value = $row['value'] ?? '';

        return is_string($value) ? $value : '';
    }
}
