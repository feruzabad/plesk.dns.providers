#!/bin/sh
set -eu

ROOT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
BUILD_DIR="$ROOT_DIR/build"
PACKAGE_DIR="$BUILD_DIR/package"
ARCHIVE="$BUILD_DIR/dns-providers.zip"

rm -rf "$PACKAGE_DIR" "$ARCHIVE"
mkdir -p "$PACKAGE_DIR/src"

cp -R "$ROOT_DIR/src/." "$PACKAGE_DIR/src/"
rm -rf "$PACKAGE_DIR/src/plib/vendor"

php -r '
$root = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$package = [
    "name" => $root["name"],
    "description" => $root["description"],
    "type" => $root["type"],
    "license" => $root["license"],
    "require" => $root["require"],
    "config" => [
        "vendor-dir" => "src/plib/vendor",
        "platform" => $root["config"]["platform"],
        "sort-packages" => true,
    ],
    "minimum-stability" => $root["minimum-stability"],
    "prefer-stable" => $root["prefer-stable"],
];
file_put_contents($argv[2], json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$ROOT_DIR/composer.json" "$PACKAGE_DIR/composer.json"

(
    cd "$PACKAGE_DIR"
    # No optimized class map: Plesk's own processes load this autoloader through
    # the extension's hooks. With a class map they include vendored files that
    # no longer exist while the extension is being removed; the PSR-4 lookup
    # checks that a file exists first.
    composer update --no-dev --no-interaction --prefer-dist
)

(
    cd "$PACKAGE_DIR/src"
    zip -qr "$ARCHIVE" .
)

printf 'Built %s\n' "$ARCHIVE"
