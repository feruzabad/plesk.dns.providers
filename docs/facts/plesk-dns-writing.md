# Writing Plesk DNS Records

Observed on Plesk Obsidian 18.0.82.2. Used by the zone import (ADR 0006).

## Interfaces

| Interface | Record types | Per-record TTL | Notes |
| --- | --- | --- | --- |
| `plesk bin dns` | A, AAAA, CNAME, NS, MX, TXT, SRV, CAA, DS, TLSA, HTTPS, PTR | Yes (`-ttl`) | Callable from the panel with `pm_ApiCli::call('dns', ...)` |
| XML API `dns/add_rec` | A, AAAA, CNAME, NS, MX, TXT, SRV, CAA, DS, PTR | No (`ttl` is rejected) | TLSA and HTTPS are not in the schema |

The extension uses `plesk bin dns` only.

## Command forms

`<sub>` is the name relative to the zone; `''` is the apex.

| Type | Arguments after `--add <domain>` |
| --- | --- |
| A / AAAA | `-a <sub> -ip <ip>` / `-aaaa <sub> -ip <ip>` |
| CNAME | `-cname <sub> -canonical <target>` |
| NS | `-ns <sub> -nameserver <host>` |
| MX | `-mx <sub> -mailexchanger <host> -priority <n>` |
| TXT | `-txt <text> -domain <sub>` |
| DS | `-ds "<key-tag> <algorithm> <digest-type> <digest>" -domain <sub>` |
| CAA | `-caa <value> -domain <sub> -tag <issue\|issuewild\|iodef>` |
| SRV | `-srv <sub> -srv-service <s> -srv-protocol <p> -srv-priority -srv-weight -srv-port -srv-target-host` |
| TLSA | `-tlsa <sub> -tlsa-port -tlsa-protocol -tlsa-usage -tlsa-selector -tlsa-matching -tlsa-cert-data` |
| HTTPS | `-https <sub> -https-priority -https-target-host [-https-protocols] [-https-target-port] [-https-ipv4-hint] [-https-ipv6-hint] [-https-force-protocols]` |

`--del` takes the same arguments. `-ttl <seconds>` sets the record's TTL.

Observed details:

- For SRV and TLSA the `_service._protocol` (or `_port._protocol`) labels are
  given as options without the underscore; Plesk builds the record name.
- CAA records are always stored with flags `0`. There is no option for flags.
- A TXT value containing a double quote is rejected.
- TLSA certificate data must have the length of the chosen hash.
- Adding a record that already exists exits with code `1`.
- Every command triggers the custom DNS backend with the full zone.
- A 300-character TXT value is stored in full.

## Limits of the import

Not expressible, and therefore refused by the import: CAA with non-zero flags,
HTTPS parameters other than `alpn`, `port`, `ipv4hint`, `ipv6hint`, and
`no-default-alpn`, TXT values with double quotes, PTR records in a domain zone.

## Live validation

On `2951453.xyz`, after unbinding and changing both sides by hand:

- The preview listed 6 provider records to copy (A, A with TTL 300, MX with TTL
  3600, CAA, SRV, TXT), 1 Plesk-only record to remove, and 1 unsupported SSHFP
  record.
- The import wrote them, bound the domain with mode `import`, and the first
  synchronization reported 0 created, 0 deleted, 1 updated (a proxied record
  switched to the zone-wide setting). TTLs were preserved. The SSHFP record
  stayed at the provider.
- With a critical CAA record at the provider the import was refused, the domain
  stayed unbound, and the provider zone was unchanged.

Not exercised live: TLSA, HTTPS, DS, and NS delegation records through the
import, and zones with more than a few dozen records.
