# Writing Plesk DNS Records

Observed on Plesk Obsidian 18.0.82.2. Used by the zone import (ADR 0006).

## Interfaces

| Interface | Record types | Per-record TTL | Notes |
| --- | --- | --- | --- |
| `plesk bin dns` | A, AAAA, CNAME, NS, MX, TXT, SRV, CAA, DS, TLSA, HTTPS, PTR | Yes (`-ttl`) | Callable from the panel with `pm_ApiCli::call('dns', ...)` |
| XML API `dns/add_rec` | A, AAAA, CNAME, NS, MX, TXT, SRV, CAA, DS, PTR | No (`ttl` is rejected) | TLSA and HTTPS are not in the schema |

The extension uses `plesk bin dns` for writes. For one deletion case it falls
back to Plesk's record API (`pm_Dns_Record::remove()`); see below.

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
- `--del` cannot find a TXT value that ends with `-` (for example the DKIM key
  record `o=-`); it reports "unable to find DNS record" although the record is
  there. Deleting it by ID with `pm_Dns_Record::remove()` works and triggers
  the backend like the CLI.
- `--del` cannot find a TXT value longer than 1007 characters either (1007
  found, 1008 not, observed 2026-11-22), nor TLSA or DS data in another letter
  case than Plesk stored it. Adding such values works; Plesk stores TXT values
  of at least 4081 characters.
- The writer tries the CLI first. When the CLI cannot find the record, it
  reads the zone through Plesk's record API, picks the one record that the
  extension compares as equal, and removes it by ID. Before 2026-11-22 the
  fallback covered only TXT values with exactly the same text, so an import
  could not remove a TLSA record with lower-case data.
- A null MX is written as `-mx '' -mailexchanger . -priority 0`. Plesk
  refuses it while other MX records exist ("Cannot setup NULL MX record while
  another MX records present").
- A DS record needs the NS record of its name. Without it Plesk's strict zone
  check rejects the zone file ("DS not at delegation point"): `dnsmng` keeps
  the previous zone in the name server and logs an error, while the database
  keeps the change. The import therefore removes a delegation's DS record
  before its NS record and adds it after.
- Plesk creates A/AAAA glue records for its own apex nameservers. They cannot
  be deleted while the apex NS records point at them ("Inconsistent zone").
  The import and the reconciliation therefore ignore address records whose
  name is the target of an apex NS record; those records are infrastructure,
  not zone content. The names of both sides count: an import leaves out
  address records at Plesk's or the provider's name-server host names on
  both sides, and the reconciliation neither creates nor deletes provider
  records at Plesk's name-server host names (a zone moved from self-hosted
  DNS often keeps its old `ns1` host at the provider).

## Limits of the import

Not expressible, and therefore refused by the import: CAA with non-zero flags,
HTTPS parameters other than `alpn`, `port`, `ipv4hint`, `ipv6hint`, and
`no-default-alpn`, TXT values that contain a double quote, PTR records in a
domain zone. Quoted TXT content at Cloudflare is read as its value first, so
the quotes of the zone-file notation are not part of it.

The import does not start while the Plesk zone has a record the extension
cannot read (2026-11-22).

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

A second run added a TLSA record, a delegation (NS with TTL 3600 and a DS at
the same name), and six HTTPS records (apex target `.`, `alpn`, `port`, both
hints, `no-default-alpn`, no parameters, TTL 600) to the provider zone:

- All nine were written and read back identically, the domain was bound, and
  the first synchronization reported 0 created, 0 updated, 0 deleted.
- The first attempt was refused for the HTTPS record: Cloudflare returned
  `alpn="h2,h3"` and Plesk stored `alpn=h2,h3`. The parameters are now compared
  in a canonical form (see the record matrix).
- Later DNS changes did not touch the HTTPS records, and `--del` removed every
  one of the nine through the same argument forms.
- Writing nine records took about 12 seconds; each command also triggers the
  DNS backend.

The import runs as a Plesk long task because of this write speed (see
[Extension runtime](extension-runtime.md)).

## Larger zones

Validated live through the long task: 60 TXT records were imported in 63
seconds, the domain was bound, and the first synchronization changed nothing.
Creating the 60 records at Cloudflare beforehand took 17 seconds without a rate
limit.

A second run imported 202 TXT records (the Cloudflare Free plan rejects the
203rd with `81045 Record quota exceeded`) in about 3.5 minutes. The preview
listed 202 records to copy and 14 to remove. The import removed the Plesk
default records, including the `_domainkey` TXT value `o=-`, kept the two
apex-NS glue A records, bound the domain in `import` mode, and the first
synchronization reported 0 created, 0 updated, 0 deleted, 202 unchanged.

With the serial format `YYYYMMDDNN` a Plesk zone can count 99 changes per day.
After that every `plesk bin dns` command prints "The limit on serial number
changes was reached" to stderr, but still exits `0`, stores the record, and
triggers the backend; only the SOA serial stops at `…99`. The provider zone is
not affected, because the SOA belongs to the provider. A local or secondary
name server fed from Plesk would not notice the later changes until the next
day. An import of more than 99 records always reaches this limit.
