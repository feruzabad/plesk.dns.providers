# Unreleased

* Ask before binding a domain to a zone that already exists at the provider
  when the first synchronization would delete or change records there. The
  form names the number of records and links to the import, which keeps
  them. A domain created with a provider choice is not bound to such a zone;
  its setup fails with the reason, and the domain stays on Plesk DNS.
* Report a Plesk record the extension cannot read as a synchronization
  failure, naming the record, and keep the provider's records of that name
  and type. Such a record used to be left out without a message, and an edit
  that made a record unreadable deleted its live counterpart.
* Synchronize TXT values up to Cloudflare's limit of 4096 bytes in wire
  format; longer values are reported instead of being dropped.
* Synchronize and import a null MX (`MX 0 .`) of a domain that accepts no
  mail.
* Read TXT values that Cloudflare stores in quotes, as its dashboard writes
  them, so such zones can be imported. A TXT value with leading or trailing
  spaces is no longer rewritten on every synchronization.
* Stop rewriting a proxied record on every synchronization when its Plesk
  record has an explicit TTL.
* Name the record in a synchronization error and say how many more failed.
* Import: remove TLSA and DS records whose data Plesk stores in lower case,
  and TXT values longer than 1007 characters; write the DS record of a
  delegation after its NS record, so Plesk's zone stays valid in between.
* Import: refuse to start while the Plesk zone has a record the extension
  cannot read, and show each record's value in the preview.
* Show the error of a failed connection or bind on the form itself instead of
  on the next page.
* Check the connection label length and the account ID format before asking
  Cloudflare.
* Handle the other zones of a DNS change when one command of it cannot be
  read.
* While Cloudflare cannot be reached, a DNS change in Plesk no longer waits
  for the connection timeout (about 11 seconds) each time. After a change
  finds Cloudflare unreachable, further changes are left to the scheduled
  retry for five minutes; the retry sends them once Cloudflare answers.
* Check a zone that waits for Cloudflare to activate it once an hour instead
  of synchronizing it every five minutes. Its history was filled with these
  runs, and they used the retry task's capacity.
* No longer write two database errors to Plesk's panel log on a fresh
  installation.
* Build the release package with the dependency versions of `composer.lock`.

# 0.1.1

* Keep a working record at the provider when its replacement is refused
  there (for example a TTL below 60 seconds) instead of deleting it.
* Change a record's value in place instead of deleting and re-creating it, so
  the name never goes without a record.
* Compare IPv6 addresses in their canonical form.
* Synchronize CNAME, MX, SRV, and other targets that contain underscores,
  such as Microsoft 365 DKIM selectors.
* Leave provider records at the panel's own name-server host names alone, and
  ignore them on both sides of an import.
* Keep settings saved while a synchronization runs, and synchronize a change
  that arrives while another synchronization of the zone is running.
* Remove the binding of a domain that no longer exists from the retry task,
  and keep failing bindings from blocking the retry of others.
* Handle every zone of a DNS change even when one of them fails.
* Accept Cloudflare account API tokens; enter the account ID with the token.
* Work on Plesk servers with MySQL: the database migration used statements
  only MariaDB accepts. The schema is now migrated only when it is out of
  date instead of on every request.
* Never break Plesk's Add Domain and Add Subscription forms; on an error the
  provider choice is left out.
* Keep a binding when Plesk reports a zone deletion for a domain that still
  exists.
* Write extension errors to Plesk's panel log again.
* Delete synchronization history older than 30 days, keeping at most 100
  runs per domain.

# 0.1.0

* Initial extension skeleton.
* Plesk DNS capture spike.
* Cloudflare record-fidelity spike.
* Fix the Add Domain provider selector: the choice was never submitted.
* Tie the creation-time provider choice to the new domain's name.
* Show failed creation-time provider setups in the domain list.
* Remove connections and stored credentials when their owner account is removed.
* Import an existing provider zone into Plesk and bind it.
* Fix the buttons on the domain page: all three were rendered into the first form.
* Let the new hosting provider bind a domain that moved from another account.
* Remove a provider connection that no domain uses.
* Optionally delete the provider zone when unbinding a domain.
* Delete removed records before creates/updates, fixing `81053` conflicts when a
  host changes A/AAAA/CNAME type.
* Show recent synchronization runs on the domain page.
* Compare HTTPS service parameters in a canonical form. An HTTPS record with
  parameters was re-created on every synchronization and blocked an import.
* Remove a reseller's connections as soon as the account is converted to a
  customer, not only on the next scheduled run.
* Run the zone import as a background task with progress, so large zones no
  longer time out. The domain list shows a running or failed import.
* Do not synchronize while the extension is disabled; catch up after it is
  enabled again.
* Remove the extension's tables, including stored credentials, on uninstall.
* Fix PHP warnings during uninstall caused by the optimized class map.
* Ship the vendored libraries in a private namespace so they cannot collide
  with Plesk's own copies.
* Use Plesk's tabs, lists, and form layout for all pages.
* Move the interface texts into a locale file.
* Choose Cloudflare proxying per host name instead of per zone; host names
  used by mail or name servers are not proxied by default.
* Keep each host name's proxy state when importing a provider zone.
* Show the proxy choices as a Plesk list table with one switch per host name,
  with Type, Name, and Content columns like the provider's own DNS screen.
* Ship the extension logo in `_meta/icons`, so the Extensions catalog and the
  extension details page show it instead of the generic extension icon.
* Add a "DNS Provider" button to every domain and an entry to the navigation.
* Add a "Server setup" tab where an administrator enables the custom DNS
  backend, detect a foreign backend instead of overwriting it, and warn on the
  domains page while DNS changes are not reaching the extension.
* Translate application failures instead of showing hard-coded English text;
  notes stored on bindings and sync runs are translated when shown.
* Use a white navigation icon so it is visible on the dark panel sidebar.
* Label the bind form's submit button "Bind domain".
* Keep Plesk's apex-nameserver glue records out of import and synchronization;
  they cannot be deleted and are not zone content.
* Delete a TXT value that ends with `-` through Plesk's record API when the
  `dns` CLI cannot find it. This unblocked the import of a DKIM `o=-` record.
* Import 202 records (the Cloudflare Free plan limit) and verify that the first
  synchronization changes nothing.
