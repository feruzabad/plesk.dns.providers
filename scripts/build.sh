#!/bin/sh
set -eu

ROOT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
BUILD_DIR="$ROOT_DIR/build"
PACKAGE_DIR="$BUILD_DIR/package"
ARCHIVE="$BUILD_DIR/dns-providers.zip"
TOOLS_DIR="$BUILD_DIR/tools"
SCOPER_VERSION="0.18.17"

rm -rf "$PACKAGE_DIR" "$ARCHIVE"
mkdir -p "$PACKAGE_DIR/src"

cp -R "$ROOT_DIR/src/." "$PACKAGE_DIR/src/"
rm -rf "$PACKAGE_DIR/src/plib/vendor"

php -r '
$root = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$lock = json_decode(file_get_contents($argv[3]), true, 512, JSON_THROW_ON_ERROR);
// PHP 8.3 is the minimum, so the polyfill has nothing to add.
$replace = ["symfony/polyfill-php80" => "*"];
$require = $root["require"];
// The package ships the versions the quality suite ran against: every
// runtime package of the lock file is pinned to its locked version.
foreach ($lock["packages"] as $locked) {
    if (!array_key_exists($locked["name"], $replace)) {
        $require[$locked["name"]] = $locked["version"];
    }
}
$package = [
    "name" => $root["name"],
    "description" => $root["description"],
    "type" => $root["type"],
    "license" => $root["license"],
    "require" => $require,
    "replace" => $replace,
    "config" => [
        "vendor-dir" => "src/plib/vendor",
        "platform" => $root["config"]["platform"],
        "sort-packages" => true,
    ],
    "minimum-stability" => $root["minimum-stability"],
    "prefer-stable" => $root["prefer-stable"],
];
file_put_contents($argv[2], json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$ROOT_DIR/composer.json" "$PACKAGE_DIR/composer.json" "$ROOT_DIR/composer.lock"

# PHP-Scoper lives in its own Composer project so that its dependencies never
# meet the extension's.
if [ ! -x "$TOOLS_DIR/vendor/bin/php-scoper" ] \
    || ! grep -q "\"version\": \"$SCOPER_VERSION\"" "$TOOLS_DIR/vendor/composer/installed.json" 2>/dev/null; then
    rm -rf "$TOOLS_DIR"
    mkdir -p "$TOOLS_DIR"
    composer require --working-dir="$TOOLS_DIR" --no-interaction --prefer-dist "humbug/php-scoper:$SCOPER_VERSION"
fi

(
    cd "$PACKAGE_DIR"
    # No optimized class map: Plesk's own processes load this autoloader through
    # the extension's hooks. With a class map they include vendored files that
    # no longer exist while the extension is being removed; the PSR-4 lookup
    # checks that a file exists first.
    composer update --no-dev --no-interaction --prefer-dist

    # Prefix the vendored namespaces, here and where the extension uses them.
    php "$TOOLS_DIR/vendor/bin/php-scoper" add-prefix \
        --config="$ROOT_DIR/scoper.inc.php" --working-dir="$PACKAGE_DIR" \
        --output-dir="$PACKAGE_DIR/scoped" --force --no-interaction --quiet
    # PHP-Scoper writes relative to the common parent of the scoped directories.
    cp -R scoped/. src/plib/
    rm -rf scoped src/plib/vendor/scoper-autoload.php

    # PHP-Scoper 0.18.17 on PHP 8.5 reports success without prefixing
    # anything, and a package with unprefixed names does not load in Plesk.
    if ! grep -rq 'DnsProvidersVendor' src/plib/library/DnsProviders \
        || grep -rqE '^use (Assert|GuzzleHttp|Psr\\Http)\\' src/plib/library/DnsProviders; then
        echo 'PHP-Scoper left vendored names unprefixed; build with PHP 8.3 or 8.4.' >&2
        exit 1
    fi

    # The autoloader is generated again from the prefixed package metadata.
    composer dump-autoload --no-dev --no-interaction
    php "$ROOT_DIR/scripts/isolate-autoload-files.php" src/plib/vendor/composer
    rm -f composer.json composer.lock
)

(
    cd "$PACKAGE_DIR/src"
    zip -qr "$ARCHIVE" .
)

printf 'Built %s\n' "$ARCHIVE"
