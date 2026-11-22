# Cloudflare Record Matrix

Observed against the Cloudflare API v4 on the Free plan with disposable zones.
Plesk record types are taken from the Plesk 18.0.82 `dns_recs` schema.

## Support

| Plesk type | Cloudflare | Notes |
| --- | --- | --- |
| `A` | Yes | `content` is the IPv4 address; `proxied` supported |
| `AAAA` | Yes | `content` is the IPv6 address; `proxied` supported |
| `CNAME` | Yes | `content` is the target; `proxied` supported |
| `MX` | Yes | `content` is the exchange; `priority` is separate |
| `NS` | Partial | Allowed on subdomains; apex NS is provider-managed |
| `TXT` | Yes | `content` is the text; quoting rules apply |
| `SRV` | Yes | Use `data` with `priority`, `weight`, `port`, `target` |
| `CAA` | Yes | Use `data` with `flags`, `tag`, `value` |
| `DS` | Conditional | Requires an `NS` record with the same name |
| `TLSA` | Yes | Use `data` with `usage`, `selector`, `matching_type`, `certificate` |
| `HTTPS` | Yes | Use `data` with `priority`, `target`, `value` |
| `PTR` | Conditional | Only in a reverse zone such as `2.0.192.in-addr.arpa` |
| `AXFR` | No | Not a DNS record type in Cloudflare |
| `SOA` | No | Provider-managed |
| `master`, `none` | No | Plesk-internal markers |

## Constraints

- TTL must be `1` (automatic) or between `60` and `86400` seconds.
- An A, AAAA, or CNAME record cannot share a name with another A, AAAA, or CNAME
  record at the apex in the tested case; Cloudflare rejected an apex CNAME when
  an A record existed.
- An identical record (same type, name, and content) is rejected with code
  `81058`.
- Reconciliation deletes records absent from the Plesk desired set before it
  creates or updates. Deleting first avoids `81053` when a host changes between
  A/AAAA/CNAME types.
- `DS` is rejected unless a matching `NS` record exists at the same name.
  Plesk/BIND has the same constraint: a DS record at a non-delegation point
  makes the zone invalid, so Plesk's own validator must only expose DS at a
  delegation point.
- `tags` are quota-limited on the Free plan; comments are supported.
- A zone can be created in `pending` status, records can be managed while
  pending, and the zone receives Cloudflare nameservers immediately.
- A zone can be deleted through the API.
- `proxied` is accepted for A, AAAA, and CNAME. Setting it to `true` forces TTL
  `1` (automatic). The reconciliation therefore compares a proxied record
  without its panel TTL; otherwise a proxied record with an explicit TTL in
  Plesk was rewritten on every synchronization (fixed 2026-11-22).
- TXT `content` is zone-file notation (observed 2026-11-21):
  - Unquoted content is stored as given but trimmed: `  padded  ` becomes
    `padded`. A long unquoted value is stored and returned as one value.
  - Quoted content is kept as written, including several strings
    (`"part1" "part2"` is one value, `part1part2`) and escapes (`\"`, `\\`).
    A quoted string longer than 255 bytes is split into several quoted
    strings, and decimal escapes (`\098`) are decoded.
  - The Cloudflare dashboard writes TXT content quoted (`"v=spf1 -all"`).
  - The extension reads a sequence of quoted strings as its value and writes
    a value quoted, in strings of at most 255 bytes, only when Cloudflare
    would change it unquoted: leading or trailing whitespace, or a leading
    quote. Before 2026-11-22 quoted content was taken literally, so a zone
    with dashboard-made TXT records could not be imported, and a value with
    surrounding spaces was rewritten on every synchronization.
- TXT content is limited to 4096 bytes in wire format, error `9015` "Record
  content exceeds the allowed length of 4096 wire format bytes": 4080
  one-byte characters (16 strings with a length byte each). The extension's
  record model used to cap TXT values at 2048 characters.
- A null MX (`MX 0 .`, RFC 7505) is accepted and returned with content `.`.
- A zone that is deleted and added again a few minutes later comes back with
  the same zone ID and its previous records (observed twice on 2026-11-21 in a
  second account). Deleting a zone on unbind is therefore not a purge: a later
  bind finds the old records, and the first synchronization removes those the
  extension manages.
- Proxying is chosen per host name (ADR 0003). Validated live: switching one
  host name on updated exactly that record, Cloudflare answered with its proxy
  addresses for it and with the origin for every other name; switching it off
  restored the origin address.

## Field mapping

| Plesk | Cloudflare |
| --- | --- |
| `host` | `name` (FQDN, trailing dot removed) |
| `value` | `content` |
| `opt` (MX) | `priority` |
| `opt` (SRV) | `data.priority`, `data.weight`, `data.port` |
| `ttl` (`null`) | `ttl: 1` (automatic) |
| Plesk `CAA` value/tag | `data.flags`, `data.tag`, `data.value` |
| Plesk `DS` value | `data.key_tag`, `data.algorithm`, `data.digest_type`, `data.digest` |
| Plesk `TLSA` fields | `data.usage`, `data.selector`, `data.matching_type`, `data.certificate` |
| Plesk `HTTPS` fields | `data.priority`, `data.target`, `data.value` |

HTTPS service parameters are written differently on the two sides. Cloudflare
returns every value quoted and keeps the given order (`port="8443" alpn="h3"`,
`no-default-alpn=""`); Plesk stores them unquoted in its own order
(`alpn=h3 port=8443`, `no-default-alpn`). Cloudflare accepts the unquoted form.
`HttpsRecord` therefore keeps the parameters in one canonical form: ordered by
SvcParamKey number, unquoted, a key without a value written bare. Without this
an HTTPS record with parameters was deleted and created again on every
synchronization and could not be imported. Cloudflare rejects a malformed `ech`
value with error `9012`.

Validated live through a Plesk change on `2951453.xyz`:

- A 418-character TXT value (a DKIM-style key) was created once. Cloudflare
  serves it as two strings and returns it through the API as one value; the
  following synchronizations left it unchanged.
- An IDN host name is stored by Plesk in its `xn--` form (`host`), with the
  Unicode form only in `displayHost`. The record was created at Cloudflare under
  the `xn--` name and left unchanged afterwards. An IDN **zone** was not tested.

## Zone lifecycle

- Create: `POST /zones` with `name`, `type: full`, `jump_start: false`.
- Status: `pending` until the registrar delegates the zone to the assigned
  Cloudflare nameservers.
- Nameservers: returned by the API; Plesk NS records must be replaced with them.
- Import: copy the provider records into Plesk, verify, create the binding in
  `import` mode, then use Plesk as the source of truth (ADR 0006).
- Delete: `DELETE /zones/{id}`; this removes all records.

## Live adapter verification

The adapter was run on PHP 8.3 against the Cloudflare API with a disposable zone:

1. Verify the token.
2. List accounts.
3. Create a `pending` zone.
4. Apply A, TXT, MX, and CAA records.
5. Snapshot the zone (4 records, 0 unsupported).
6. Delete the zone.

The full-zone reconciliation path created the four records and reported zero
failures.

## Not yet verified

- IDN/punycode behavior.
- Wildcard proxying and CNAME flattening edge cases.
- DNSSEC state and DS records at the apex.
- Rate-limit behavior for bulk record changes.
- Cloudflare paid-plan features and tags.
