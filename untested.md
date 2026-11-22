# Untested Scenarios

Scenarios the end-to-end test of 2026-11-21 did not cover, so they can be
picked up later. That run tested release 0.1.1 on the Plesk test server
(Plesk Obsidian 18.0.82.4, Debian 13, MariaDB) against the Cloudflare API: a
clean uninstall and install, the server setup, connections, binding, 25 record
edge cases, proxying, drift, lifecycle events, outages, lock contention,
malformed backend payloads, tenancy, import, and a reinstall.

Each entry says why it was not tested and how it could be tested. When a
scenario has been validated, record the result in `docs/facts` and remove the
entry here.

## Never tested

### Provider and credentials

- **Cloudflare account API tokens** (`cfat_` prefix). Verification goes through
  `accounts/{id}/tokens/verify` and needs the account ID; whether such a token
  can list accounts is not documented. Not tested because no account-owned
  token was available. Test: create an account token with Zone:Read,
  Zone:Edit, DNS:Read, and DNS:Edit, add a connection with its account ID, bind
  a disposable zone.
- **Rate limiting.** HTTP 429 handling and `Retry-After` under bulk changes (a
  template reset or an import of a large zone). Cloudflare accepted 202
  sequential writes without a limit, so a 429 was never seen.
- **Slow provider responses.** Only a connect timeout (10 s) was tested. A
  provider that accepts the connection and answers slowly can hold a request
  for up to 30 s. Such a timeout counts as an outage like a failed connection
  (unit-tested only), but an answer that is merely slow, under 30 s, is waited
  for every time. Test: delay traffic to `api.cloudflare.com` on the test
  server only (for example with an HTTP proxy that sleeps) and change records,
  including during an import.
- **Cloudflare record comments and tags.** Whether a value change (PATCH)
  keeps a comment or tag set in the Cloudflare dashboard.
- **Proxying a private address.** Whether Cloudflare refuses `proxied: true`
  for an A record in a private range, and how the sync reports it.
- **Never-activated zones.** Cloudflare removes pending zones that are not
  activated after some time. The binding should then report that the provider
  zone was not found; only a manual zone deletion was tested.

### DNS records and zones

- **Live answers from Cloudflare's name servers.** All checks used the API.
  The delegated zone was left untouched, so neither record propagation nor the
  addresses Cloudflare returns for proxied host names were checked with `dig`.
- **IDN zones.** A zone whose own name is internationalized (`xn--…`). Only IDN
  host names inside a zone were tested. Needs a registrable IDN domain.
- **Deleting a delegation at Cloudflare.** Removing the NS and DS records of a
  delegated subdomain in one synchronization. Cloudflare requires the NS
  record while a DS record exists; the deletion order there is unverified.
- **DNSSEC.** Plesk's DNSSEC extension, DS records at the apex, and a signed
  zone.
- **Reverse zones.** Plesk's `createPTRs` and `deletePTRs` backend commands
  are parsed but were never received from Plesk.
- **Secondary (slave) mode.** A bound domain whose Plesk DNS zone is switched
  to secondary mode.
- **Domain aliases with DNS.** An alias zone of a bound domain.

### Plesk lifecycle

- **Domain rename.** Renaming a bound domain. Expected: Plesk sends `delete`
  for the old name and `create` for the new one, so the binding is removed and
  the provider zone kept.
- **Server-wide DNS template changes.** "Apply DNS template changes" to all
  zones, which should send one backend payload with several zones. Only crafted
  multi-zone payloads were tested.
- **Plesk's own DNS server switched off.** The custom backend while Plesk's
  local DNS service is disabled.
- **Another custom DNS backend in real use.** Only the detection and the
  refusal to overwrite were tested, not two integrations competing.
- **Plesk on MySQL.** The schema migration was tested against MySQL 8.0 in
  Docker; the whole extension was never run on a Plesk server with MySQL (for
  example Ubuntu).

### Concurrency

- **A change arriving during a running synchronization.** Lock contention was
  tested with an external lock holder: the change was queued and the retry task
  synced it. The extra round inside `SyncBinding::sync()`, where the running
  synchronization picks up the request itself, was not exercised live.

### Tenancy

- **A customer and its reseller's import task.** Whether a customer can see an
  import task started by its reseller (the task has no domain context).

## Fixes of 2026-11-22 not validated live

Unit-tested only. The test server could not be reached by SSH when they were
made.

- **Outage window.** With `api.cloudflare.com` unreachable on the test server
  (for example a blackholed address in `/etc/hosts`), the first DNS change of
  a bound domain should take about 11 seconds and note the outage; further
  changes within five minutes should return at once with a `queued` run and
  the binding waiting with the "provider could not be reached" note. After the
  address is restored, `sync-retry.php` should synchronize them and clear the
  `provider_unreachable_cloudflare` setting. Also check that the setting is
  gone after an uninstall.
- **Hourly activation check.** A binding whose Cloudflare zone stays pending
  should get one `retry` run per hour, not one every five minutes, while a
  binding in error is still retried every five minutes.
- **Bind confirmation.** Binding to an existing Cloudflare zone with other
  records should stop on the form with the number of records and an "Import
  the zone instead" link; with "Replace the records of an existing provider
  zone" selected it should bind and replace them. A domain created with the
  provider choice for such a zone should show "setup failed" with the reason
  and stay on Plesk DNS. A proxied Plesk record with an explicit TTL counts as
  a change although the synchronization leaves it alone, so such a zone asks
  for the confirmation once without need.
- **Retry task during an outage.** It still tries every binding it lists, up
  to 20 per run at about 10 seconds each. Whether that is acceptable for a
  long outage with many bound zones was not measured.

## Covered in earlier sessions, not re-run on 0.1.1

- The successful creation-time choice in Add Domain and Add Subscription (a
  new domain bound to the chosen connection). On 2026-11-21 only the failure
  path ran, because the trial license allows one more domain and the only
  registrable test domain was already in use.
- Moving a bound domain to another hosting account (orphaned binding, then
  replaced by the new hosting provider), validated on 2026-11-11.
- A reseller binding its customer's domain, validated on 2026-11-12.
- Converting a reseller to a customer (cleanup through `client_update`),
  validated on 2026-11-11.
- An import of more than 99 records and Plesk's daily SOA serial limit,
  validated on 2026-11-12.
