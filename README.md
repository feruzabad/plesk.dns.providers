# DNS Providers for Plesk

Provider-agnostic DNS integration for Plesk. Cloudflare is the first provider.

## Status

Early development / spike phase. The extension identifier, storage schema, and
public APIs may change before the first stable release.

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
dependencies and the relocatable extension loader.

## Layout

- `src/` — Plesk extension root (`meta.xml`, `plib`, `htdocs`, `_meta`)
- `src/plib/library/DnsProviders/` — namespaced application code
- `tests/` — unit and contract tests
- `docs/` — committed project facts and decisions

## Documentation

- [Project facts](docs/README.md)
- [Plesk DNS capture](docs/facts/plesk-dns-capture.md)
- [Cloudflare record matrix](docs/facts/cloudflare-record-matrix.md)
- [Extension runtime](docs/facts/extension-runtime.md)
- [Tenancy and authorization](docs/facts/tenancy-and-authorization.md)
- [Writing Plesk DNS records](docs/facts/plesk-dns-writing.md)

## License

Apache-2.0. See `LICENSE`.
