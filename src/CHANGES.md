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
* Add a "DNS Provider" button to every domain and an entry to the navigation.
