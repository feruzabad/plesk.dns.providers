<?php

declare(strict_types=1);

use Isolated\Symfony\Component\Finder\Finder;

/*
 * Moves the vendored libraries into a private namespace for the release
 * package.
 *
 * Plesk loads the extension's autoloader inside its own processes, and Plesk
 * ships its own Guzzle and PSR packages. Without the prefix, whichever copy is
 * loaded first is used by both.
 *
 * Run by scripts/build.sh inside the package directory.
 */
return [
    'prefix' => 'DnsProvidersVendor',
    'finders' => [
        Finder::create()->files()->in('src/plib/vendor'),
        // Only the namespaced application code refers to vendored classes.
        Finder::create()->files()->in('src/plib/library/DnsProviders'),
    ],
    'exclude-namespaces' => [
        'PleskExt\DnsProviders',
        'Composer',
        // Plesk's service container registers its logger under the global
        // interface name; the package ships no copy of psr/log.
        'Psr\Log',
    ],
    // Classes of Plesk and of this extension that live in the global namespace.
    'exclude-classes' => [
        '/^pm_/',
        '/^Zend_/',
        '/^Modules_/',
        'EventListener',
    ],
    // Nothing of the vendored code stays in the global namespace.
    'expose-global-constants' => false,
    'expose-global-classes' => false,
    'expose-global-functions' => false,
];
