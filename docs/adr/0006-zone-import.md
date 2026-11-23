# ADR 0006: Importing an Existing Provider Zone

## Status

Accepted for v1.

## Context

A domain is often already live at the provider before Plesk manages its DNS.
A normal bind makes Plesk the source of truth immediately and would overwrite
the live zone with Plesk's template records. ADR 0003 allows a one-time import
at activation.

## Decision

- Import is a separate, explicit action for an unbound domain whose zone
  already exists at the provider. It never creates a provider zone.
- The Plesk zone is **replaced** by the provider zone: provider records are
  written into Plesk, and Plesk records the provider does not have are removed.
  Merging is not offered, because Plesk's template records would then be pushed
  to the live zone.
- The apex NS records are left alone on both sides.
- An import must not add or delete provider records. After writing, the Plesk
  zone is read back and compared with the provider zone. The domain is bound
  only when nothing would be created or deleted at the provider. Otherwise the
  domain stays unbound, the provider zone is untouched, and the differences are
  shown.
- Records are written through `plesk bin dns`, so Plesk validates each one. A
  record the utility cannot express exactly is rejected, not approximated.
  The DS record of a delegation is removed before and added after its NS
  record, so Plesk's zone stays valid in between. A record the utility
  cannot find for removal is removed by ID through Plesk's record API.
  (Amended 2026-11-22.)
- The import does not start while the Plesk zone has a record the extension
  cannot read: such a record can neither be compared nor removed.
  (Decided 2026-11-22.)
- TTLs are preserved per record.
- Every host name keeps the proxy state it has at the provider; the states are
  stored with the binding (ADR 0003). The proxy setting chosen for the import
  is only the default for records added later. The one permitted change is a
  host name whose address records are proxied inconsistently at the provider;
  it is listed before the import is confirmed. (Decided 2026-11-11; the import
  used to switch every record to one zone-wide setting.)
- Provider record types the extension does not model are reported. They are
  not copied to Plesk and are never touched at the provider, by the import or
  by later synchronizations.
- The user sees a preview of all of the above and confirms it.
- The binding is stored with mode `import`. From then on it behaves like any
  other binding: Plesk is the source of truth.

## Consequences

- A zone containing a record Plesk cannot store cannot be imported until that
  record is changed at the provider. This is deliberate: binding anyway would
  delete the record on the first synchronization. An "import anyway" option was
  considered and rejected on 2026-11-11.
- A failed import can leave the Plesk zone partly rewritten. Running the import
  again continues from the current state.
- Records are written one command at a time, about one second each. The import
  therefore runs as a Plesk long task, started after the preview is confirmed.
  The account that started it is resolved and authorized again when the task
  runs. One import per domain runs at a time. (Decided 2026-11-11; the import
  used to run inside the web request.)
- The result is reported by the task and in the extension's domain list. A
  failed import shows its first error there until the domain is bound or
  imported again.
