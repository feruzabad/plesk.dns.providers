<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'PleskExt\\DnsProviders\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/DnsProviders/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($path)) {
        require_once $path;
    }
});

require_once __DIR__ . '/../vendor/autoload.php';
