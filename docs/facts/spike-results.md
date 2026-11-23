# Spike Results

Environment: Plesk Obsidian 18.0.82.2 to 18.0.82.4 on Debian 13 and Ubuntu
22.04 aarch64 (MariaDB), PHP 8.3 and 8.4, Cloudflare API v4, Free plan.

| Area | Result |
| --- | --- |
| Extension runtime | Installable ZIP; namespace/composer loader works after Plesk flattens `src/plib` |
| DNS capture | Custom backend chosen; full zone on `create`/`update`; `delete` has an empty record list |
| Backend failure | Non-zero exit is logged but does not block or roll back the Plesk DNS operation |
| Cloudflare records | A, AAAA, CNAME, MX, NS, TXT, SRV, CAA, DS, TLSA, HTTPS, PTR (reverse zone) |
| Cloudflare limits | TTL 1 or 60–86400; duplicate identical records rejected; DS requires NS at the same name |
| Live adapter | Created a pending zone, applied A/TXT/MX/CAA, snapshotted 4 records, deleted the zone |
| Full Plesk → Cloudflare sync | 16 records created, 1 unchanged, 0 failures; deleting one Plesk record removed exactly one Cloudflare record |
| Uninstall safety | `dnsConnector.custom` is removed on uninstall only when this extension owns the active backend |
| Tenancy | Admin/reseller only; customers excluded; hosting-provider policy implemented and unit-tested; native `manage_dns` gates resellers |
| UI slice | Admin/reseller panel loads; schema created; encrypted connection saved; binding created a Cloudflare zone and synced 17 records; unbind works |
| Account isolation | Admin and reseller see only their own connections; customer is redirected away with permission denied |
| Pending intent | A creation-time provider intent was consumed by the backend, the domain was bound and synced, and domain deletion removed the binding |
| Sync operations | Per-zone MySQL lock, sync-run history and domain-page table, and a 5-minute retry task; a forced error was recovered by the retry script |
| Proxy toggle | Binding-level proxying applied to all A/AAAA/CNAME records, verified in Cloudflare, then restored |
| Release build | Production-only ZIP (~730 KB with Guzzle 8) installed cleanly and auto-synced a record |
| Form hook (browser) | Admin Add Domain drawer shows the selector; after fixing the sub-form key the choice is posted, the intent is stored by Plesk's creation task and consumed by the backend `create` |
| Form hook tenancy (browser) | Reseller is offered only its own connection, never the administrator's; customer is denied the extension page |
| Creation-time choice | Intent tied to the zone name; a failed bind is recorded, shown as "setup failed", not retried, and cleared on domain deletion |
| Account removal | Removing a reseller removed its connection and credentials within a second (event listener); the scheduled task is the safety net |
| Zone import | Existing Cloudflare zone copied into Plesk with TTLs, bound in `import` mode; first sync created and deleted nothing; an unstorable record blocks the bind |
| Import record types | TLSA, DS, delegation NS, and six HTTPS variants imported and bound; first sync changed nothing; HTTPS parameters needed a canonical form |
| Import as a long task | Progress reported, domain bound, first sync changed nothing; a refused record ended the task with an error and no binding. Browser-validated as administrator and as reseller |
| Import of 60 records | 63 seconds in the long task, bound, first sync changed nothing; Plesk's daily SOA serial limit (99) does not block writes |
| Import of 202 records | Cloudflare Free accepts 202 records and rejects the next (`81045`); import bound the domain, first sync changed nothing, apex-NS glue kept, `o=-` TXT removed through the record API |
| Long TXT, IDN host | A 418-character TXT value and an `xn--` host name were created once and not touched by later synchronizations |
| Disabled extension | Plesk keeps running the backend; the extension now holds changes back while disabled and catches up after it is enabled |
| Uninstall | Drops the extension's tables, removes the task and the backend registration; reinstall starts empty |
| Form hook submits | Add Subscription (admin) and Add Domain (reseller) bound the new domain to the chosen connection; a customer's form has no provider section |
| Proxy per host name | The domain page shows a Plesk list table with Type/Name/Content/Proxy status and a `pul-switch` per host; one host switched on and off, only that record changed at Cloudflare |
| Entry points | "DNS Provider" button next to "DNS" on the domain card and a navigation entry; visible to a reseller, hidden from a customer, direct URL refused for a customer |
| Server setup | Administrator enables the custom DNS backend from the new tab; warning on the domains page while it is not enabled; a foreign backend is detected and not overwritten |
| Catalog icon | `_meta/icons/{32,64,128}.png` are served as `/extras/dns-providers/_meta/icons/128x128.png`; the Extensions catalog and details page show the cloud logo instead of Plesk's generic icon |
| Reseller domain page | A reseller bound its customer's domain, changed one proxy host, synchronized, and unbound with zone deletion |
| Rebind after a move | Domain moved to a reseller and back; each new hosting provider replaced the orphaned binding with its own |
| Reseller converted to customer | Connection, credentials, and binding removed four seconds after the conversion (`client_update`); the scheduled task is the safety net |
| Left-behind binding | Removed by the previous hosting provider with the "Unbind" button; the new one then bound the domain |
| Connection removal | Refused while a domain is bound; otherwise removes the connection and its credentials |
| Zone deletion on unbind | Optional checkbox; deleted the bound zone in a second account, live zone untouched |
| Clean install and uninstall (2026-11-14) | Uninstalled to a server without the extension or a custom backend, then ran `docs/release-checklist.md`: tables and task created, backend off with a warning until enabled from "Server setup", unbound change ignored, bind/add/change/delete synced, disabled extension held a change back and the retry task caught up, unbind deleted the zone in a second account, `extension -g` kept all data |
| Review fixes (2026-11-14) | A value change was one PATCH (record ID kept, nothing deleted); an underscore CNAME target was created; a provider A record at Plesk's `ns1` name survived a sync; a TTL-30 replacement was refused while the live record stayed; Plesk itself stores AAAA values compressed; the upgrade added `resync_requested` |
| Review fixes, Plesk part (2026-11-14) | The schema migration ran on MySQL 8.0.46 (Docker; the old statement fails with 1064) and upgraded the test server's MariaDB to version 1; DNS off sends no backend call, DNS on an `update`, and a domain's `delete` arrives after its row is gone; an extension error reached `panel.log`; pruning kept 100 of 125 synthetic runs |
| Install and upgrade (2026-11-14) | Clean install (7 tables, schema version 1, task, backend off until enabled, bind, sync, paused change caught up by the retry task, uninstall left nothing); an upgrade over an installed build kept connection, credentials, binding, and history and added `resync_requested` |
| End-to-end test on Debian (2026-11-21) | Plesk 18.0.82.4: clean uninstall and install, server setup, CSRF and escaping, connections, bind and first sync, 25 record edge cases, type changes, TTL limits, proxying, drift (Plesk wins, unsupported types kept), DNS off/on, disabled extension, suspension, creation-time choice (failure path), outages, invalid credentials, lock contention, malformed and multi-zone backend payloads, reseller and customer isolation, account removal, import, external zone deletion, reinstall. 14 findings |
| Fixes of the end-to-end findings (2026-11-22) | Validated live in a second account: unreadable Plesk record reported and its live record kept; TXT up to 4080 characters synced, 4081 refused with the record named and the live value kept; null MX synced and imported; quoted and multi-string TXT imported; padded TXT and proxied records with a TTL no longer rewritten; TLSA with lower-case data and TXT values over 1007 characters removed by the import; delegation NS/DS written in a valid order; form errors shown on the form; no `panel.log` errors on a fresh installation; a payload with unreadable commands still synchronized its valid zone; the build ships the locked versions |
| Live checks of the later fixes (2026-11-22) | Test build on the server, domain bound to a throwaway zone in the second account. Outage: with `api.cloudflare.com` blackholed, the first DNS change took 11.1 seconds (cURL 28) and noted the outage, the next took 1.0 second and was queued; the retry task synchronized both and cleared the note. A pending zone synchronized a moment ago was skipped by the retry task, and synchronized once when its last synchronization was two hours old. Binding to the zone with one record only at Cloudflare stopped on the form with "1 of its records" and the import link (the import preview listed that one record); with "Replace" selected it bound and deleted exactly that record. A stored creation-time choice for that zone failed with the reason shown in the domain list. Uninstalling removed the outage setting. Restored afterwards |
| Install and upgrade checks (2026-11-22) | A package built with the versions of `composer.lock` (738 KB). An upgrade over an installed build with the domain bound to a throwaway zone in the second account kept connections, credentials, binding, and history; the backend stayed enabled and a later change reached the provider. Clean install: 7 tables, schema version 1, retry task, no `panel.log` errors, backend off with the warning until enabled from Server setup (the command is shown), a change on an unbound domain called no provider, bind and first synchronization, adding, changing, and deleting a record each synchronized, a change while disabled caught up by the retry task, unbind deleted the zone, uninstall removed tables, task, settings, and the backend registration, and Plesk DNS kept answering. The demo data was restored afterwards |
| End-to-end test on Ubuntu (2026-11-23) | Plesk 18.0.82.4 on Ubuntu 22.04 aarch64 with MariaDB 10.6, a VMware VM. The package installed cleanly; Server setup enabled the backend. Add Domain with a provider choice refused the account's existing zone with other records ("setup failed", zone untouched); Add Subscription bound the emptied zone (15 records, second sync changed nothing). Plesk sent one payload with every zone for "Apply DNS Template Changes" to all zones and for an IP remap, and the bound zone synced once. Alias zones were ignored, a stopped BIND changed nothing, and a secondary zone kept syncing Plesk's records. A comment set at Cloudflare survived address and proxy changes; a proxied private address failed with `9003` for that record only; a proxied record with an explicit TTL was not rewritten; NS and DS of a delegation were deleted in one sync; Cloudflare's nameservers answered with the synced values. Renaming the bound domain removed the binding and left the zone untouched. Slow, silent, and blocked API traffic and lock contention: see `extension-runtime.md`. Found: a Plesk PTR record was synced as `<ip>.<zone>` and re-created on every sync, and the bind check counted a proxied record with an explicit TTL as a change; both were fixed the same day (next row). The parked zone used for the test was restored from its backup and verified against it |
| Fixes of the Ubuntu findings (2026-11-23) | A test build (PHP 8.4, scoped) on the Ubuntu server, the parked zone used with the user's consent and restored afterwards. A creation-time choice refused at a zone with other records logged the translated message instead of its key. Binding again with proxy web records and a proxied record with a Plesk TTL went through without asking; the first sync changed nothing. IPv4 and IPv6 reverse records in Plesk reached Cloudflare as nothing, and a second sync changed nothing. A secondary zone left the binding `disabled` with its note and sent nothing; back to primary, the waiting change synced. During a blackholed outage a retry run tried the provider once (5.3 s) instead of once per binding. A rename wrote the end of the binding to `panel.log`. A build on PHP 8.5 was not scoped and failed in Plesk; the build stops in that case |
| Release 0.1.0 (2026-11-23) | Package 751 KB, built with PHP 8.4 (`composer:2.8`) from the versions of `composer.lock` (Guzzle 8.5.2). The release checklist ran on the Ubuntu server with a build of the same code and Guzzle 8.5.1 (8.5.2 changes only the stream handler, which is not used with cURL), with the parked zone used by consent and restored afterwards: an upgrade over an installed build with the domain bound kept connection, binding, and history, the backend stayed enabled, the token verified, and an added and a deleted record reached Cloudflare. Clean install: the uninstall removed tables, task, settings, and the backend switch, and Plesk DNS kept working; the install created 7 tables, schema version 1, and the task, with the backend off; changes on an unbound domain called no provider before and after the backend was enabled from the command line; with the connection restored from a backup, bind, add, change, and delete each synchronized, and a change made while the extension was disabled was caught up by the retry task. Not run: unbinding with zone deletion (the only zone was the parked one) and the Server setup button. The final package then installed cleanly on the same server, the restored connection verified its token, and a DNS change logged no error |
| Quality | 257 tests, PHPStan max, PHP-CS-Fixer, deptrac all green on PHP 8.3 and 8.4 with the dependencies of `composer.lock` (Guzzle 8.5.2) |

## Not yet validated

- Nameserver activation.
- IDN zones (an IDN host name inside a zone works).
- Coexistence with another custom DNS backend.
- Cloudflare account API tokens: verification follows Cloudflare's
  documentation, but no account token was available; whether such a token can
  list accounts is not documented.
- Plesk with MySQL; both test servers use MariaDB.

## Resolved during the latest session

- The `81053` conflict on a first sync was reproduced with a new Cloudflare zone
  that already contained a `www` A record while Plesk desired a `www` CNAME.
  The reconciler used to create/update before deleting. It now deletes records
  absent from the desired set first, then creates/updates. Verified live; the
  retry task also healed the earlier failed run. A regression test covers it.
- Sync history is rendered on the domain page from `dns_providers_sync_runs`.

## Test hygiene

Temporary spike scripts were removed. The current demo state is tracked in
`handover.md`: the extension is installed, the backend is enabled, and
`2951453.xyz` is delegated to Cloudflare. Do not delete that zone.
