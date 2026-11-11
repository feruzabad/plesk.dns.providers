# Extension Runtime

Observed on Plesk Obsidian 18.0.82.2, Debian 13.

## Requirements

- Plesk 18.0.82 or newer
- PHP 8.3 or newer
- Linux

The Plesk panel may run a newer PHP version; the extension code must remain
compatible with PHP 8.3.

## Packaging

The repository uses a Plesk extension root under `src/`:

```text
src/
  meta.xml
  htdocs/
  plib/
    controllers/
    hooks/
    library/
    scripts/
    views/
    vendor/
```

Install a package with:

```sh
plesk bin extension --install /path/to/dns-providers.zip
```

Plesk **flattens** `src/plib` into `plib/modules/<extension-id>/` during
installation. Composer's generated PSR-4 paths are therefore not relocatable
because the development layout uses `src/plib/vendor` and
`src/plib/library`.

The extension therefore ships a small PSR-4 loader in
`src/plib/library/autoload.php`:

- Composer's vendor autoloader is loaded first.
- A dedicated autoloader maps `PleskExt\DnsProviders\` to the installed
  `library/DnsProviders/` directory.

## Release build

`scripts/build.sh` creates `build/dns-providers.zip` with production-only
Composer dependencies. It generates a build-only `composer.json` without the
extension's PSR-4 mapping; the extension loader in `plib/library/autoload.php`
is responsible for application classes. The resulting package is about 510 KB
instead of the development vendor tree.

## UI routing

Extension pages are served through the extension's `index.php` entry point:

```text
/modules/<extension-id>/index.php/index/<action>
```

The bare `/modules/<extension-id>/` serves the default action. Manual links
must include `index.php/index/`; `/modules/<extension-id>/index/<action>`
returns Plesk's 404 page.

## Form hook

`hooks/Form.php` injects a "DNS provider" section into Plesk's Add Domain and
Add Subscription forms (`pm_Hook_Form`). Browser-validated as administrator on
Plesk 18.0.82.2 with the Add Domain drawer:

- `getSubForms()` runs on the form `GET`, on the `POST`, and once more inside
  Plesk's domain-creation long task (CLI SAPI, session client still resolvable).
- `pm_Form_SubForm::process()` is **not** called in the web request. It runs in
  the long task, after validation and immediately before the domain is created.
  The backend `create`/`update` capture followed one second later and consumed
  the pending intent.
- The sub-form key must be alphanumeric (`Extension::FORM_KEY`). Zend names the
  fields `<key>[field]` after stripping other characters, while Plesk's frontend
  collects embedded-form values by matching field names against the original
  key. With the former key `dns-providers` the selector rendered, but the form
  always posted an empty selection and no intent was ever stored.
- The trial license caps the number of domains; when the cap is reached the Add
  Domain drawer does not open.

- The Add Subscription drawer renders the same section (form
  `adminpanel-form-final-createsubscription`); its submit was not exercised.

- Plesk calls the sub-form's `isValid($data)` in the same long task, just before
  `process()`, with the data of the **whole** form. On Add Domain the new domain
  name is at `domainName.name` (as typed, not lowercased). This is the only
  place the sub-form can learn the name; `$_POST` is empty in the task.
- The Add Subscription form names the field
  `subscription[domainInfo][domainName]`. The matching data path is assumed, not
  observed, because that form was not submitted.

The choice is stored with the zone name and applied once by the backend (see
ADR 0005). Validated live: choosing a connection for a name Cloudflare rejects
left the domain on Plesk DNS, the extension listed it as "setup failed" with the
provider error, a later DNS change did not retry, and deleting the domain
removed the failure.

Tenancy, validated with a temporary reseller and customer through Plesk's
"log in as" impersonation from the administrator session:

- A reseller without a connection gets no "DNS provider" section; the
  administrator's connection is not offered.
- A reseller with its own connection is offered only "Plesk DNS" and that
  connection, and its extension page lists only its own connection and the
  domains of its customers.
- A customer opening the extension URL is redirected with "Permission denied".
- A subscription created for the reseller's customer stayed on Plesk DNS.

Not validated in a browser:

- Submitting the Add Subscription form, and submitting Add Domain as a reseller.
  Both need a new system user on this server.
- The customer's Add Domain form. The trial license allows three domains, so the
  drawer could not be opened for a customer that already owns a subscription.
  The hook uses the same actor check that denied the customer the extension
  page.

## Script execution

Run an extension script through Plesk:

```sh
plesk bin extension --exec dns-providers dns-backend.php
```

The custom DNS backend is registered as:

```sh
plesk bin server_dns --enable-custom-backend \
  "/usr/local/psa/bin/extension --exec dns-providers dns-backend.php"
```

Plesk probes the backend with an empty payload (`[]`) during registration. The
script must exit `0` for the probe.

Observed privilege behavior:

- The backend invoked by Plesk's DNS manager runs as `root`.
- A direct `plesk bin extension --exec` invocation did not have permission to
  write a root-owned file.

## Connection removal and zone deletion

Validated live as administrator on Plesk 18.0.82.2:

- A connection that a binding still uses shows the number of domains and
  offers no removal.
- An unused connection is removed after confirmation; its row in
  `dns_providers_credentials` is deleted with it.
- Unbinding with "Also delete the zone at the provider" deleted a pending zone
  that the extension had created in a second Cloudflare account. The active
  zone of the same domain in the first account kept answering.

Several `pm_Form_Simple` forms on one page share the submit button id
`btn-send`, and Plesk binds the button script by id. `domain.phtml` rewrites the
id per form; without that all buttons are rendered into the first form.

## Long task (zone import)

Observed on Plesk 18.0.82.2:

- A task is a class `Modules_DnsProviders_Task_<Name>` in
  `plib/library/Task/<Name>.php` extending `pm_LongTask_Task`, listed by
  `hooks/LongTasks.php`. Its default ID is `task_<name>` in lower case
  (`task_importzone`).
- `pm_LongTask_Manager::start()` works from a root CLI script and returns
  immediately; Plesk's `task-async-executor.php` runs the task within a second.
- Parameters set before the start are available in `run()`. A parameter set in
  `run()` is visible to later `statusMessage()` calls, also after the task
  threw.
- `pm_ApiCli::call('dns', ...)` works inside the task.
- An exception from `run()` sets the status `error` and is written to
  `panel.log` with a stack trace.
- Finished tasks stay in the queue until they are dismissed in the panel or
  removed with `cancel()` / `cancelAllTasks()`.

- Plesk shows a failed task with its status message as the title and the
  exception message below it. The task therefore keeps the reason in a separate
  parameter and returns a short status message.
- A task started without a domain context is shown to the account that started
  it, also to a reseller impersonated from the administrator session.

Validated live through the task manager: an import of eight records reported
12, 37, 62, 99 percent, bound the domain in `import` mode, and its first
synchronization changed nothing. An import with a record Plesk cannot store
ended with status `error`, the explanatory message, and no binding.
`pre-uninstall.php` cancels the extension's tasks.

Validated in the browser as administrator: confirming the preview shows "The
import was started", the domain list shows "import running", Plesk's task
toast shows the progress and then the result, and the domain is bound. With a
critical CAA record the toast shows the error and the domain list shows
"import failed" with the reason. As a reseller the same flow showed the toast
and the status, with the reseller's own connection only.

## Disabled extension

Observed on Plesk 18.0.82.2 with `plesk bin extension --disable dns-providers`:

- The custom DNS backend stays registered, and Plesk keeps running it through
  `extension --exec`. A DNS change made while the extension was disabled was
  synchronized to the provider and recorded as a normal `backend` run.
- Disabling therefore hides the extension's pages and hooks but does not pause
  synchronization. Whether it should is undecided.
- Enabling the extension again needed no repair.

## Scheduled retry

`post-install.php` registers `sync-retry.php` with Plesk's scheduler every five
minutes. The task ID is stored in `pm_Settings`; `pre-uninstall.php` removes the
task. The task processes bindings in `error` or `pending` state.

## Failure behavior

A non-zero backend exit is logged by Plesk, but the local DNS change is still
committed. Provider synchronization can therefore be recorded as a retryable
state without blocking Plesk's local DNS operations.

Per-zone synchronization uses `GET_LOCK`/`RELEASE_LOCK` in the Plesk database.
Each run is recorded in `dns_providers_sync_runs` with trigger, counts, status,
and error.

The binding table has a `proxy_web_records` flag. Cloudflare proxying is applied
to every A/AAAA/CNAME record in the zone when enabled.

## Validation

The extension was installed from a ZIP, executed as the custom DNS backend, and
correctly parsed live `create`, `update`, and `delete` payloads on Plesk
18.0.82.2.
