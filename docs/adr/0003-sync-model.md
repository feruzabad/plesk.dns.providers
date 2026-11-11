# ADR 0003: Synchronization Model

## Status

Accepted for the spike.

## Context

Plesk remains the DNS control plane. The provider is an external authoritative
DNS service. A user can edit records directly in Cloudflare, and the provider can
change or reject records.

## Decision

- Plesk is the source of truth after a domain is activated.
- Every `create`/`update` capture performs a full-zone reconciliation:
  desired Plesk records are applied; provider records not present in Plesk are
  removed.
- Provider-managed apex NS and SOA records are excluded from reconciliation.
- A domain binding has an explicit state: `pending`, `active`, `error`,
  `disabled`, `deleting`, or `orphaned`.
- Provider failures do not block the Plesk DNS operation. They are recorded on
  the binding, shown in the UI, and retried by a scheduled worker.
- Unsupported records are reported per record, not silently dropped.
- Deletion of the provider zone on domain removal is configurable; the default
  is to keep the zone.
- Unbinding keeps the provider zone. The account that manages the binding can
  ask for the zone to be deleted as part of the unbind; this is an explicit,
  unchecked-by-default choice. Only the zone the binding recorded is deleted: if
  the provider now has a zone with another ID for that name, nothing is deleted.
  When the provider refuses, the binding is kept. (Decided 2026-11-10.)
- Removing a connection never touches the provider. It is refused while any
  binding uses the connection, and it deletes the stored credentials.
- A binding's ownership invariant is re-checked on every sync. If the domain has
  moved outside the connection owner's subtree, the binding becomes `orphaned`
  and syncing stops.
- A per-zone lock serializes the backend, UI-triggered sync, and scheduled sync.
- A disabled extension does not synchronize. DNS changes made meanwhile leave
  the binding `pending`; the scheduled retry synchronizes it after the
  extension is enabled again. (Decided 2026-11-11.)
- Uninstalling the extension removes its connections, credentials, bindings,
  and history. Provider zones are kept. (Decided 2026-11-11.)
- Bidirectional sync is out of scope for v1. Import at activation is a one-time
  operation.

## Consequences

- Manual Cloudflare edits are overwritten on the next reconciliation. This must
  be explained in the UI.
- The reconciler must be idempotent and tolerate duplicate backend invocations
  (`create` followed by `update`).
- Provider rate limits and partial failures need bounded retries with backoff.
- Drift detection can reuse the same full-zone snapshot path.
