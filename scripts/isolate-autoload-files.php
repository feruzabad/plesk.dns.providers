<?php

declare(strict_types=1);

/*
 * Composer loads each "files" autoload entry once per process, keyed by a hash
 * of the package name and path. Plesk's own vendor tree contains some of the
 * same packages, so in a process where Plesk loaded its copy first, Composer
 * would skip the extension's prefixed copy of the same file. Giving the
 * extension's entries their own keys makes both load.
 *
 * Usage: php isolate-autoload-files.php <vendor/composer directory>
 */

$directory = rtrim($argv[1] ?? '', '/');
$filesMap = $directory . '/autoload_files.php';

if (!is_file($filesMap)) {
    // No package registers files; nothing to isolate.
    exit(0);
}

$keys = array_keys(require $filesMap);

foreach ([$filesMap, $directory . '/autoload_static.php'] as $file) {
    $source = file_get_contents($file);

    if ($source === false) {
        fwrite(STDERR, "Cannot read $file\n");
        exit(1);
    }

    foreach ($keys as $key) {
        $source = str_replace("'" . $key . "'", "'" . md5('dns-providers:' . $key) . "'", $source);
    }

    file_put_contents($file, $source);
}
