# Extension Runtime

Observed on Plesk Obsidian 18.0.82.2, Debian 13.

## Requirements

- Plesk 18.0.82 or newer
- PHP 8.3 or newer
- Linux

The Plesk panel may run a newer PHP version; the extension code must remain
compatible with PHP 8.3.

## Database schema

Plesk runs on MariaDB (Debian, the test server) or MySQL (for example
Ubuntu), so the schema uses only statements both accept. MySQL 8.0 rejects
`ADD COLUMN IF NOT EXISTS` and `ADD INDEX IF NOT EXISTS` (error 1064), so
`DatabaseSchema` checks `information_schema` before it adds a column or an
index.

The installed schema version is stored in `dns_providers_schema`. Every
entry point calls `ensure()`, which reads that one row and runs the DDL only
when the version is older than `DatabaseSchema::VERSION`; a named lock keeps
two first requests from migrating at once. It looks the table up in
`information_schema` before reading it: Plesk's database adapter writes every
failed query to `panel.log` as an error, so probing the missing table would
log two errors on every fresh installation. Raise `VERSION` with every schema
change. Checked against MySQL 8.0.46 in Docker (fresh install, a migration
from an older schema, no DDL on the next call) and MariaDB on the test
server.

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

`src/_meta/icons/{32x32,64x64,128x128}.png` are installed under
`share/modules/<extension-id>/_meta/icons/` and served as
`/extras/<extension-id>/_meta/icons/128x128.png`. The Extensions catalog and
the extension details page use the 128px file; without it Plesk shows its
generic `catalog/icons/128/extension.png`. The current icons are the white
cloud from `htdocs/images/dns-provider-nav.svg` on the brand blue `#2f7fd1`
rounded square, generated at the three sizes.

The extension therefore ships a small PSR-4 loader in
`src/plib/library/autoload.php`:

- Composer's vendor autoloader is loaded first.
- A dedicated autoloader maps `PleskExt\DnsProviders\` to the installed
  `library/DnsProviders/` directory.

## Release build

`scripts/build.sh` creates `build/dns-providers.zip` (about 730 KB since Guzzle 8):

1. Copies `src/` and installs production-only Composer dependencies with a
   build-only `composer.json`. It has no PSR-4 entry for the extension (the
   loader in `plib/library/autoload.php` is responsible for application
   classes) and replaces `symfony/polyfill-php80`, which PHP 8.3 does not need.
   It pins every runtime package to its version in `composer.lock`, so the
   package ships what the quality suite ran against.
2. Runs PHP-Scoper (`scoper.inc.php`) over the vendor tree and
   `library/DnsProviders`. Guzzle, the PSR packages, and `beberlei/assert` move
   to the `DnsProvidersVendor\` namespace, and the extension's `use` statements
   follow. Classes of Plesk (`pm_*`, `Zend_*`) and the extension's own classes
   keep their names, and so does `Psr\Log`: Plesk's service container
   registers its logger under the global `Psr\Log\LoggerInterface` name, so a
   prefixed name found nothing and every message went to the PHP error log.
   `psr/log` is a development dependency only; at runtime Plesk's copy is
   used. Messages appear in `/var/log/plesk/panel.log` as
   `ERR [extension/dns-providers]` (2026-11-14). PHP-Scoper is installed into `build/tools` as its own
   Composer project at a pinned version. On PHP 8.5 (the `composer:2` image
   since late 2026) PHP-Scoper 0.18.17 reports "Successfully prefixed" and
   prefixes nothing; such a package fails in Plesk with `Class
   "Assert\Assertion" not found` (observed 2026-11-23). The build stops when
   the extension's code is left without the prefix; PHP 8.4 (`composer:2.8`)
   builds correctly.
3. Regenerates the Composer autoloader from the prefixed package metadata,
   without an optimized class map (see Uninstall).
4. Gives Composer's `files` autoload entries their own keys
   (`scripts/isolate-autoload-files.php`). Composer loads each such file once
   per process by a hash of package and path; Plesk ships some of the same
   packages, so the extension's copy would be skipped where Plesk's was loaded
   first.

Why: Plesk loads the extension's autoloader inside its own processes (hooks,
event listener, long tasks), and Plesk has its own `guzzlehttp` and `psr`
packages in `/opt/psa/admin/plib/vendor`. Unprefixed, whichever copy is loaded
first serves both.

Validated live with the scoped package: backend synchronization, the retry
task, token verification, zone lookup, and the mapping of a Cloudflare error to
the extension's exception. In that process `DnsProvidersVendor\GuzzleHttp\Client`
was loaded and `GuzzleHttp\Client` was not.

Tests and static analysis run against the unprefixed source; only the release
package is scoped.

## UI routing

Extension pages are served through the extension's `index.php` entry point:

```text
/modules/<extension-id>/index.php/index/<action>
```

The bare `/modules/<extension-id>/` serves the default action. Manual links
must include `index.php/index/`; `/modules/<extension-id>/index/<action>`
returns Plesk's 404 page.

## User interface

Observed on Plesk 18.0.82.2:

- The pages use Plesk's own components: `renderTabs` for the top-level pages
  (domains, provider connections, and server setup for administrators),
  `pm_View_List_Simple` with `renderList` for every table, `pm_Form_Simple`
  for every form, and the `form-box` / `form-row` markup for read-only details.
- `pageTitle` is rendered by Plesk's layout as the page heading; a view must
  not print its own `<h1>`.
- One `pm_View_List_Simple` per action. Each list that can be reloaded has its
  own data action returning `fetchData()` as JSON (`index-data`,
  `connections-data`, `domain-data`).
- A list created with `pageable => false` prints "NaN items total". The lists
  are pageable with 100 entries per page.
- Sorting and searching work on the cell's text. A column with `noEscape`
  holds markup, so a name that should be sortable is a plain-text column and
  its link is a separate column.
- `renderSmallTools` renders a button row; it is used for "Back" on pages
  without a form. `uplevelLink` had no visible effect.
- Texts live in `plib/resources/locales/en-US.php` (`$messages`, parameters as
  `%%name%%`). Controllers call `self::lmsg()`, views `$this->lmsg()`, hooks,
  the long task, and the sub-form `pm_Locale::lmsg()`. A missing key is shown
  as `[[key]]` at run time only; `tests/Unit/LocaleTest.php` checks that every
  key used exists and every key defined is used.
- Application failures raise a message key (`Application\Exception\UserError`);
  the page translates it. Provider and Plesk errors are already text and are
  shown as they are. Notes stored on a binding or a sync run keep an `i18n:`
  prefix and are translated when the page is rendered.
- Plesk submits a `pm_Form_Simple` in the background and reads `status`,
  `statusMessages`, and `formMessages` from the JSON answer. An action that
  answers with a redirect can add its message with `pm_View_Status`; it is
  shown on the next page. An action that stays on the form must answer
  `{"status": "error", "statusMessages": [{"status": "error", "content": …}]}`;
  the content is HTML, so it is escaped. A message added with
  `pm_View_Status` there appears only on the next page the user opens, so a
  failed connection or bind would go unreported on the form.
- The proxy choices are a Plesk list table (`div.list` + `table`) inside a
  `pm_Form_Simple` note element. A note element renders its value as HTML
  unchanged. The switch is the Plesk UI Library's `pul-switch` markup:
  `<label class="pul-switch">` around the label, a checkbox, and
  `span.pul-switch__indicator`. It is not a Zend form element; the form posts
  the checkbox state as a normal field. A hidden input with value `0` before
  the checkbox makes an unchecked switch post `0`.
- Validated in the browser: the table renders with Type, Name, Content, and
  Proxy status columns; clicking a switch toggles it; saving and synchronizing
  changes exactly that record at Cloudflare; the default switch works the same
  way.

Validated in the browser as administrator with the scoped package: both tabs,
the domain page, sync, unbind, the import preview and import, bind, the
connection form, the blocked removal of a connection in use, and the "DNS
provider" section of the Add Subscription form.

## Entry points in Plesk's own pages

`hooks/CustomButtons.php`, validated in the browser as administrator:

- `PLACE_DOMAIN_PROPERTIES_DYNAMIC` with the section
  `SECTION_DOMAIN_PROPS_DYNAMIC_HOSTING` puts a "DNS Provider" button next to
  "DNS" in the "Hosting & DNS" group of a domain's card.
- With `contextParams` Plesk appends `dom_id` (subscription) and `site_id`
  (domain) to the link. The domain page accepts `id`, `site_id`, or `dom_id`.
- `PLACE_ADMIN_NAVIGATION` and `PLACE_RESELLER_NAVIGATION` with
  `SECTION_NAV_HOSTING` add "DNS Providers" to the left navigation under
  "Hosting Services". The icon is not shown there.
- A `visibility` callback decides per request; it shows the entries to
  administrators and resellers that may use the extension, never to customers.
- Icons are served from `htdocs/images/`.

The domain page is where one domain is managed: for an unbound domain it links
to bind and import with the domain preselected (`?domain_id=`); for a bound
domain it shows the proxy choices first, then sync, history, and unbind.

Validated in the browser on 2026-11-12: a reseller sees the navigation entry
and the "DNS Provider" button on a domain of its customer; a customer sees
neither and the extension URL for the customer redirects with "Permission
denied". The navigation icon uses the white `dns-provider-nav.svg`; the blue
domain-card icon is invisible against the dark navigation bar.

Validated in the browser on 2026-11-12: with two unbound domains, the bind and
import pages preselect the domain given in `?domain_id=` and list both.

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
  `adminpanel-form-final-createsubscription`).

- Plesk calls the sub-form's `isValid($data)` in the same long task, just before
  `process()`, with the data of the **whole** form. On Add Domain the new domain
  name is at `domainName.name` (as typed, not lowercased). This is the only
  place the sub-form can learn the name; `$_POST` is empty in the task.
- The Add Subscription form names the field
  `subscription[domainInfo][domainName]`; the choice submitted there was stored
  with the right zone name, so the matching data path is confirmed.
- Both forms prefill the system user's name and a generated password, so a
  submit needs only the domain name.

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

Validated in a browser on 2026-11-11, after deleting the demo domain in Plesk
so that its name was free for a zone in the second Cloudflare account:

- Add Subscription as administrator with a connection chosen: the domain was
  created, the provider zone was created, and the domain was bound (`pending`,
  because that zone is not delegated). The stored choice was consumed. This is
  the first creation-time choice seen to bind successfully.
- Add Domain as a reseller (creating a new subscription) with the reseller's
  own connection: only "Plesk DNS" and that connection were offered, and the
  domain was bound with the reseller as the managing account.
- The Add Domain form of that reseller's customer has no "DNS provider"
  section and no field of the extension.
- A new Cloudflare zone for a name that already resolves is filled by
  Cloudflare with scanned records. The first synchronization deleted the five
  that Plesk did not have and created the one that was missing.

## Server setup

The "Server setup" tab is visible to administrators only. It reads
`ServiceNodeConfiguration.dnsConnector` and shows one of three states:

- `not enabled`: a form enables the backend with
  `server_dns --enable-custom-backend` and the command
  `/usr/local/psa/bin/extension --exec dns-providers dns-backend.php`.
- `enabled`: the backend is active and owned by this extension.
- `owned by another integration`: another command is registered. The page does
  not overwrite it; it explains that this extension receives no DNS changes.

The domains page repeats the warning while changes are not reaching the
extension. A reseller sees the warning but cannot open the setup tab.

Validated in the browser on 2026-11-12 as administrator: disabling the backend
showed the form and the warning, enabling it from the page registered the
command, the status message appeared, and a Plesk DNS change reached Cloudflare
afterwards. A foreign `custom_script` produced the conflict state without a
form; restoring the extension's command brought the active state back.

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

- Plesk's DNS manager starts the backend command as `root`, but the
  extension's script runs as `psaadm`: a file it wrote on 2026-11-22 (Ubuntu
  22.04) was owned by `psaadm`. An earlier note said `root`; the script needs
  no root rights.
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

- The custom DNS backend stays registered, and Plesk keeps running it and the
  scheduled task through `extension --exec`. Before the extension checked its
  own state, a DNS change made while it was disabled was synchronized.
- A disabled extension must not synchronize (decided 2026-11-11). The backend
  and the retry task ask `pm_Extension::getById()->isActive()`. While disabled,
  the backend sends nothing to the provider and sets the binding to `pending`
  with a note; domain deletions are still recorded.
- Validated live: a change made while disabled did not reach Cloudflare and
  created no sync run, also not when the retry task ran. After enabling, the
  next retry run created the record and the binding was `active` again.

## Uninstall

Validated live with `plesk bin extension --uninstall dns-providers`:

- `pre-uninstall.php` removes the scheduled task, cancels long tasks, disables
  the DNS backend if it points at this extension, and drops the seven
  `dns_providers_*` tables, including the encrypted credentials. Provider
  zones are not touched.
- Plesk removes the extension's `ModuleSettings` rows itself.
- Plesk DNS changes worked right after the uninstall.
- Upgrading with `extension -g` or installing over an existing version does not
  run `pre-uninstall.php`; data is kept.
- A fresh install creates the tables and the scheduled task. It does **not**
  enable the custom DNS backend, because that setting affects every DNS zone on
  the server. The admin enables it from the "Server setup" tab (or with the
  `server_dns` command below); the domains page warns until it is enabled.
- The production autoloader must not use an optimized class map. Plesk's
  uninstall process has the extension's autoloader loaded through its hooks,
  and with a class map it printed dozens of `include(): Failed to open stream`
  warnings for vendored PSR files that were already deleted. Without the class
  map the PSR-4 lookup checks for the file first, and the uninstall is silent.

## Scheduled retry

`post-install.php` registers `sync-retry.php` with Plesk's scheduler every five
minutes. The task ID is stored in `pm_Settings`; `pre-uninstall.php` removes the
task. The task processes bindings in `error` or `pending` state and bindings
with an open `resync_requested` flag, least recently changed first. It also
deletes synchronization runs older than 30 days and keeps at most 100 runs
per domain; a binding that keeps failing records one run every five
minutes.

During an outage a run tries a provider once: when a binding finds it
unreachable, the provider's other bindings wait for the next run (the
five-minute window applies to backend changes only). Each attempt waits for
the connection timeout, and a provider that accepts connections but does not
answer costs up to 30 seconds, so trying every binding of a run of 20 would
last longer than the four to five minutes between runs. Measured on
2026-11-23 with two bindings and `api.cloudflare.com` blackholed to
`192.0.2.1` and `100::1`: one attempt, 5.3 seconds, because cURL splits the
10-second connect timeout between the two addresses (validated live).

Plesk's panel log keeps errors only by default: it held no warning at all,
and a warning the extension wrote did not appear (2026-11-23). The extension
therefore writes the end of a binding by a rename as an error.

## Failure behavior

A non-zero backend exit is logged by Plesk, but the local DNS change is still
committed. Provider synchronization can therefore be recorded as a retryable
state without blocking Plesk's local DNS operations.

Plesk waits for the backend, so its time adds to every DNS change. A lock
held by another process makes a change wait 10 seconds, queue a
resynchronization, and return; the retry task synchronizes it once the lock
is free (observed 2026-11-21).

A provider that does not answer is noted as unreachable, and DNS changes in
the following five minutes do not wait for it (ADR 0003). Observed on
2026-11-22 with `api.cloudflare.com` blackholed in `/etc/hosts` (`192.0.2.1`
and `100::1`): the first change took 11.1 seconds (the 10-second connect
timeout), recorded the cURL error, and noted the outage; the next one took 1.0
second and was queued, and the retry task synchronized both once the address
was restored. The test server's
`/etc/hosts` has no newline at its end, so a test line must start with one;
otherwise it extends the panel's own host entry, and the API name points at
the server itself (cURL 60, a certificate for another name, which also counts
as unreachable).

Slow and silent providers, observed on 2026-11-23 with the API traffic of the
test server delayed by `tc netem` (a `prio` qdisc with a `u32` filter for the
API address, the name pinned to that address in `/etc/hosts`) or held by a
relay that passed the TLS handshake and kept the answer back:

- 1.5 seconds per packet: a record change in Plesk took 10 seconds, all of it
  spent waiting for the synchronization. Slow answers are waited for every
  time.
- 9 seconds per packet: cURL error 28 "SSL connection timeout" after 10.2
  seconds. The 10-second connect timeout includes the TLS handshake. It
  counted as unreachable; the next change was queued in 0.2 seconds.
- Answer held for 35 seconds after the handshake: cURL error 28 "Operation
  timed out after 30002 milliseconds with 0 bytes received" after 30.2
  seconds. It counted as unreachable, and the next change was queued in 0.2
  seconds.
- A change made while a manual synchronization of the zone ran waited for the
  zone lock: with 1.5 seconds per packet it got the lock after the
  synchronization (13.9 seconds) and synchronized again; with 3 seconds per
  packet it gave up after the lock's 10 seconds, was recorded as `queued`, and
  the running synchronization took it in its second round.

The outage is kept in the extension's settings (`pm_Settings`, key
`provider_unreachable_<provider>`), not in a table, so it needs no schema
change. A request counts as unreachable when Guzzle reports it with PSR-18's
`NetworkExceptionInterface`, that is without any response (read in the Guzzle
sources, 2026-11-22):

- Guzzle 7.16.1 throws `ConnectException` for a failed DNS lookup,
  connection, or TLS handshake, an empty reply, and every timeout.
- Guzzle 8.3.1 to 8.5.2, the locked version (the later releases add request
  validation and change the stream handler only), throws `ConnectException`
  for a failed DNS lookup, connection, proxy, or TLS handshake, including
  certificate errors;
  `ConnectTimeoutException` or `NetworkTimeoutException` for a timeout before
  the response headers; and `NetworkException` for send and receive errors
  and an empty reply. A timeout after the headers is a
  `ResponseTimeoutException`, which is not a network exception.

A backend payload command that cannot be read (an unknown command type or an
invalid zone name) is skipped and logged; the other zones of the payload are
handled.

Per-zone synchronization uses `GET_LOCK`/`RELEASE_LOCK` in the Plesk database.
Each run is recorded in `dns_providers_sync_runs` with trigger, counts, status,
and error.

The binding table has a `proxy_web_records` flag, the default for host names
without a choice. The choices are in `dns_providers_record_proxy` (binding,
host name, proxied) and are deleted with the binding.

## Validation

The extension was installed from a ZIP, executed as the custom DNS backend, and
correctly parsed live `create`, `update`, and `delete` payloads on Plesk
18.0.82.2.
