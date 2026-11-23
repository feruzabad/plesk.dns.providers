# Release Checklist

Use this for every release package. Steps marked *server* run on a Plesk
installation, not on the development machine.

## Before the build

- [ ] Bump `version` and `release` in `src/meta.xml`; keep `Extension::VERSION`
      in sync.
- [ ] Add the user-visible changes to `src/CHANGES.md`.
- [ ] Update `docs/facts` when observed Plesk or Cloudflare behavior changed.
- [ ] Run `composer install`, so the checks use the versions of
      `composer.lock`. A `vendor` directory from before a lock update tests
      other versions than the package ships.
- [ ] Run the quality suite (`composer check`) on PHP 8.3 and 8.4. All four
      checks must pass.
- [ ] Check that no credentials, token values, or server-specific paths are in
      the tree or the changelog.

## Build

- [ ] Run `composer build` (or `scripts/build.sh` on the test server) with PHP
      8.3 or 8.4, for example in the `composer:2.8` image. PHP-Scoper 0.18.17
      prefixes nothing on PHP 8.5; the build then stops with a message.
- [ ] The ZIP is about 730 KB and contains production dependencies only.
- [ ] Inspect the ZIP: no `tests/`, no lock file of the development tree, no
      `.git`, and no development dependencies.
- [ ] PHP-Scoper moved Guzzle, the PSR HTTP packages, and Assert into
      `DnsProvidersVendor`; the ZIP has no `vendor/psr/log`.
- [ ] The package versions in the ZIP's `vendor/composer/installed.json`
      equal the runtime packages of `composer.lock`.
- [ ] The Composer autoloader has no optimized class map (uninstall warnings).

## Clean install (*server*)

Use a server without the extension and without a custom DNS backend.

- [ ] `plesk bin extension --install /path/to/dns-providers.zip`.
- [ ] `post-install.php` created the `dns_providers_*` tables and the
      `sync-retry.php` scheduled task.
- [ ] The extension page opens; the administrator sees the "Server setup" tab.
- [ ] The domains page warns that the custom DNS backend is not enabled.
- [ ] Enabling it from "Server setup" succeeds; the page then shows the command
      `/usr/local/psa/bin/extension --exec dns-providers dns-backend.php`.
- [ ] A DNS change on an unbound domain does not call a provider and does not
      fail the Plesk operation.
- [ ] Add a Cloudflare connection with a test token.
- [ ] Bind a disposable domain. The provider zone is created and the first
      synchronization succeeds.
- [ ] Add, change, and delete a record in Plesk; each change reaches the
      provider and a sync run is recorded.
- [ ] Disable the extension, change a record, and confirm that nothing reaches
      the provider. Enable it again and confirm the retry task catches up.
- [ ] Unbind with "Also delete the zone" and confirm the provider zone is gone.
- [ ] Uninstall. The backend is disabled only when it points at this extension;
      the tables, credentials, and scheduled task are removed.
- [ ] A DNS change still works on Plesk DNS after the uninstall.

## Upgrade (*server*)

- [ ] `plesk bin extension -g /path/to/dns-providers.zip` over the previous
      version keeps connections, bindings, and history.
- [ ] The backend stays enabled and a DNS change still reaches the provider.

## Publish

- [ ] Tag the commit (`v<version>`) and create the GitHub release with the ZIP.
- [ ] Add the ZIP checksum to the release notes.
- [ ] Keep the previous release package available for rollback.
