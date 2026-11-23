# DNS Providers for Plesk

Provider-agnostic DNS integration for Plesk. Cloudflare is the first provider.

## Status

Pre-release (0.1.0). The features below work and were validated on a Plesk
18.0.82 test server; see [spike results](docs/facts/spike-results.md) for what
was verified and what was not. The storage schema and the provider contract may
still change before the first stable release.

- Provider connections per administrator or reseller, credentials encrypted.
- Binding a domain to a provider zone, with full-zone synchronization on every
  DNS change in Plesk, a retry task, and a per-domain history.
- Importing a zone that already exists at the provider.
- A provider choice in the Add Domain and Add Subscription forms.
- A "Server setup" page for the administrator to enable the custom DNS backend;
  the domains page warns while DNS changes are not reaching the extension.

## Goal

Let Plesk administrators and resellers connect one or more DNS provider
accounts and bind selected domains to a provider zone. Customers continue to
manage DNS records in Plesk; the provider that hosts the zone is transparent to
them. Plesk remains the source of truth for DNS records after a domain is
activated.

The first provider is Cloudflare. Additional providers are added behind a strict
provider contract, without changing the core domain model.

## Requirements

- Plesk Obsidian 18.0.82 or newer
- PHP 8.3 or newer
- Linux
- Composer 2

## Development

Dependencies are installed into `src/plib/vendor` so the `src` directory can be
packed as a Plesk extension.

```sh
docker run --rm --user "$(id -u):$(id -g)" \
  -e COMPOSER_HOME=/tmp/composer \
  -v "$PWD":/app -w /app composer:2 \
  composer install
```

Quality checks:

```sh
composer check
```

Individual checks:

```sh
composer cs:check
composer phpstan
composer deptrac
composer test
```

Release package:

```sh
composer build
```

This produces `build/dns-providers.zip` with production-only Composer
dependencies, moved into a private namespace with PHP-Scoper, and the
relocatable extension loader.

Build with PHP 8.3 or 8.4. PHP-Scoper 0.18.17 leaves every name unprefixed on
PHP 8.5, and the build then stops. The `composer:2` image runs PHP 8.5;
`composer:2.8` runs PHP 8.4:

```sh
docker run --rm -v "$PWD":/app -w /app composer:2.8 composer build
```

## Layout

- `src/` — Plesk extension root (`meta.xml`, `plib`, `htdocs`, `_meta`)
- `src/plib/library/DnsProviders/` — namespaced application code
- `src/plib/resources/locales/` — interface texts
- `tests/` — unit and contract tests
- `docs/` — committed project facts and decisions

## Documentation

- [Project facts](docs/README.md)
- [Plesk DNS capture](docs/facts/plesk-dns-capture.md)
- [Cloudflare record matrix](docs/facts/cloudflare-record-matrix.md)
- [Extension runtime](docs/facts/extension-runtime.md)
- [Tenancy and authorization](docs/facts/tenancy-and-authorization.md)
- [Writing Plesk DNS records](docs/facts/plesk-dns-writing.md)
- [Release checklist](docs/release-checklist.md)

## License

Apache-2.0. See `LICENSE`.
