# Plesk DNS Capture

Observed on Plesk Obsidian 18.0.82.2, Debian 13. Entries dated 2026-11-22 and
later were observed on Plesk Obsidian 18.0.82.4, Ubuntu 22.04 aarch64.

## Custom DNS backend

Plesk supports one server-wide custom DNS backend:

```sh
plesk bin server_dns --enable-custom-backend '<command>'
plesk bin server_dns --disable-custom-backend
```

Plesk invokes the command with a JSON array on stdin. Exit code `0` means
success. Plesk starts the command as `root`, but `extension --exec` runs the
extension's script as `psaadm`: a file the script wrote was owned by `psaadm`
(2026-11-22).

Commands:

| Command | Meaning |
| --- | --- |
| `create` | Zone created |
| `update` | Zone changed |
| `delete` | Zone removed |
| `createPTRs` | Reverse records to create |
| `deletePTRs` | Reverse records to delete |

Zone payload:

```json
[
  {
    "command": "update",
    "zone": {
      "name": "example.com.",
      "displayName": "example.com.",
      "soa": {
        "email": "admin@example.com",
        "status": 0,
        "type": "master",
        "ttl": 86400,
        "refresh": 10800,
        "retry": 3600,
        "expire": 1209600,
        "minimum": 10800,
        "serial": "2026110903",
        "serial_format": "YYYYMMDDNN"
      },
      "rr": [
        {
          "host": "www.example.com.",
          "displayHost": "www.example.com.",
          "type": "A",
          "displayValue": "192.0.2.10",
          "opt": "",
          "value": "192.0.2.10",
          "ttl": null
        }
      ]
    }
  }
]
```

Observed details:

- A record add/delete produced an `update` command containing the **full zone**.
- Creating a domain produced a `create` command followed by an `update`, both
  containing the full zone.
- Deleting a domain produced a `delete` command with the zone name and an empty
  record list.
  The domain's row in `domains` was already gone when the backend ran
  (2026-11-14).
- Switching a domain's DNS service off (`dns --off`, `site --update -dns
  false`) called the backend not at all; switching it on produced an `update`
  with the full zone (2026-11-14). A `delete` for a domain that still exists
  keeps the binding.
- The first invocation in a sequence can contain an empty stdin payload
  (`[]` or an empty string).
- A record change while the domain's DNS service is off calls the backend not
  at all; switching DNS on sends the full zone with all changes (2026-11-21).
- Suspending a subscription (`subscription --webspace-off`) and activating it
  again each send one `update`; the DNS zone stays enabled (2026-11-21).
- Plesk runs DNS operations one after another. Eight `plesk bin dns` commands
  started in parallel called the backend in sequence, and the first call
  already saw all eight records (2026-11-21).
- Enabling the custom backend only probes it with `[]`; the existing zones are
  not sent (2026-11-22).
- Several zones in one payload (2026-11-22): "Apply DNS Template Changes" with
  "Apply the changes to all zones" sent one payload with an `update` for every
  zone, and so did remapping the server's IP address (`ipmanage --remap`).
  `server_dns --add` changes the template and applies it only to zones nobody
  changed by hand, one payload per zone.
- Adding a PTR record (`dns --add <domain> -ptr '' -subnet <ip>/<mask>`) sent
  one payload with two commands (2026-11-22): an `update` of the domain's zone,
  which now has a `PTR` row whose host is the IP address (`"host":
  "192.168.0.180"`, value the domain, `opt` the mask), and `createPTRs` without
  a zone (`{"command": "createPTRs", "ptr": {"ip_address": "192.168.0.180",
  "hostname": "alpha.test"}}`). Deleting it sent `update` and `deletePTRs`.
- A domain alias with DNS has a zone of its own (2026-11-22): creating it sent
  `create <alias>` with the primary's records under the alias name, deleting
  it `delete <alias>`. A change to the primary sent one payload with an
  `update` of the alias zone and of the primary zone.
- Switching a zone to secondary (`dns --set-secondary`) sent an `update` with
  `soa.type` `slave` and the full record list; adding the primary server's
  address (`-primary`) and switching back (`--set-primary`) each sent another
  `update`. The primary's address is not in the record list (2026-11-22).
- Renaming a domain (`domain --update <old> -new_name <new>`) sent one payload
  with `delete <old>`, whose records already carry the new name, and `update
  <new>`; there is no `create` (2026-11-22).
- With BIND stopped (`systemctl stop named`), record changes still called the
  backend (2026-11-22).
- A zone's rows include Plesk's own entries that are not DNS records: type
  `AXFR` (transfer restrictions) and `master` (the primary servers of a
  secondary zone). The extension ignores them.
- Records have no provider-independent ID.
- `ttl` was `null` for records without an explicit TTL.
- `opt` carries the MX priority, the SRV priority/weight/port tuple, the CAA
  flags/tag, and the TLSA usage/selector/matching-type tuple.
- The backend is global. Enabling it affects every DNS zone on the server.
- The backend coexists with the local Plesk DNS server; Plesk continues to
  maintain its local zone.
- `server_dns --enable-custom-backend` validates the command by invoking it with
  an empty payload (`[]`). The command must exit `0` for that probe.
- A non-zero exit during a real DNS operation is logged by Plesk, but it does
  **not** block or roll back the local DNS change. The local change persists.
- The extension's backend script runs as `psaadm` (see above); a direct
  `--exec` test could not write a root-owned file either.

## Event handlers

Plesk exposes DNS events through `plesk bin event_handler`:

- `dns_record_create`
- `dns_record_update`
- `dns_record_delete`
- `domain_dns_update`
- `dns_zone_turn_on`
- `dns_zone_turn_off`
- `dns_zone_switch_to_master`
- `dns_zone_switch_to_slave`
- `dns_zone_soa_record_update`

A record change produced both `dns_record_create` and `domain_dns_update`.
Parameters are passed as environment variables:

```text
NEW_DOMAIN_NAME=example.com
NEW_HOSTNAME=www.example.com.
NEW_TYPE=A
NEW_VALUE=192.0.2.10
OLD_DOMAIN_NAME=example.com
OLD_HOSTNAME=www.example.com.
OLD_TYPE=A
OLD_VALUE=192.0.2.10
```

Observed details:

- Handlers run as `root` (`id -u` = 0), even though `USER`/`LOGNAME` are set to
  `psaadm`.
- The payload is record-level, not a zone snapshot.
- Handlers run asynchronously through the Plesk task manager.

## Implications

- The custom backend is the only seam that delivers a complete desired zone
  state in one call. It is the natural fit for idempotent full-zone
  reconciliation.
- Its server-wide scope is a product constraint: only one custom DNS backend can
  be active, and enabling it affects zones that are not managed by this
  extension.
- Event handlers are useful for lifecycle signals and invalidation, but are not
  sufficient on their own for reliable zone reconciliation.
- Any implementation must have an explicit opt-out path: disabling or
  uninstalling the extension must restore Plesk's default DNS backend.

## Open questions

- Behavior when the extension is disabled while its backend remains registered.
- Interaction with another DNS integration extension.
- How to distinguish expected provider failures (record-level validation,
  rate limits) from coding failures in the backend exit code.
- Whether Plesk retries a failed backend invocation automatically.
