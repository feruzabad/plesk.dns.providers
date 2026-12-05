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
- Plesk waits for the backend, so a provider that does not answer at all (no
  connection, or no response in time) is noted as unreachable. For five
  minutes after that, DNS changes from Plesk are not sent to it: the binding
  waits with a note and the retry task synchronizes it. Manual
  synchronizations and the retry task still try the provider; the first
  answer ends the outage. (Amended 2026-11-22; every DNS change used to wait
  for the 10-second connect timeout.) A retry run tries a provider once: when
  it finds the provider unreachable, the provider's other bindings wait for
  the next run. (Amended 2026-11-23; every binding used to wait for the
  timeout, so a run could last longer than the time between runs.)
- The retry task synchronizes bindings in error and bindings with a waiting
  change every five minutes. A binding that synchronized successfully but
  whose provider zone is not active yet (name servers not delegated) is
  synchronized once an hour, which updates its status. (Amended 2026-11-22;
  such a binding used to be synchronized every five minutes.)
- Unsupported records are reported per record, not silently dropped. A Plesk
  record the extension cannot represent fails the synchronization with its
  name and reason, and provider records of the same type and name are kept,
  as for a record the provider refuses. Plesk's own entries in the zone
  (transfer restrictions, primary servers of a secondary zone) are not
  records. (Amended 2026-11-22; such a record used to be left out without a
  message, so an edit that made a record unreadable deleted it at the
  provider.) Neither are Plesk's reverse records, PTR rows named after one of
  the domain's addresses: they belong to reverse zones. (Amended 2026-11-23;
  they were sent as a PTR record named `<address>.<zone>`, again on every
  synchronization, and an IPv6 one failed it as unreadable.)
- Binding to a provider zone that already exists asks for a confirmation when
  the first synchronization would delete or change records there; the page
  offers the import instead. Records the synchronization leaves alone (the
  provider's apex name servers, address records at name-server host names,
  records of an unreadable Plesk record) do not count, and an import is not
  asked. (Decided 2026-11-22; binding used to replace such records without
  asking.) The provider plans the first synchronization with the arguments
  the synchronization uses, so the check and the synchronization agree.
  (Amended 2026-11-23; the check compared the records itself and counted a
  proxied record with an explicit Plesk TTL as a change.)
- Deletion of the provider zone on domain removal is configurable; the default
  is to keep the zone. Renaming a domain ends its binding the same way: the
  provider zone belongs to the old name and is kept. The end of the binding is
  written to Plesk's panel log with the new name. (Decided 2026-11-23; the
  binding used to end without a trace.)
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
  A call that does not get the lock within ten seconds requests one more
  synchronization (`resync_requested`) and returns; the running
  synchronization repeats while requests arrive (at most three rounds), and
  the retry task takes a request that is still open. A synchronization reads
  the binding again once it holds the lock and writes only its status
  columns. (Amended 2026-11-14.)
- Proxying is chosen per host name, not per zone. The panel has no field for
  it, so the choice is stored with the binding, by host name: all address
  records (A, AAAA, CNAME) of one name share it. A name without a choice
  follows the default of the binding, which is off unless enabled. A name that
  an MX, NS, or SRV record of the zone points to is never proxied by default,
  only by an explicit choice. Saving the choices stores one for every host name
  of the zone, so changing the default later affects new records only.
  (Decided 2026-11-11; proxying used to be one flag for the whole zone.)
- A disabled extension does not synchronize. DNS changes made meanwhile leave
  the binding `pending`; the scheduled retry synchronizes it after the
  extension is enabled again. (Decided 2026-11-11.)
- A zone that Plesk serves as a secondary is not synchronized: its records
  come from another primary server, and Plesk's stored copy is not the zone.
  The binding is `disabled` with a note, like a zone whose DNS service is off;
  when the zone is primary again, Plesk sends it and the synchronization
  catches up. (Decided 2026-11-23; Plesk's stored records used to be
  synchronized.)
- Uninstalling the extension removes its connections, credentials, bindings,
  and history. Provider zones are kept. (Decided 2026-11-11.)
- Bidirectional sync is out of scope for v1. Import at activation is a one-time
  operation.

## Consequences

- Manual Cloudflare edits are overwritten on the next reconciliation. This must
  be explained in the UI. (Done 2026-12-05: the domain page says so, and
  "Compare with the provider" shows what the next synchronization would
  create, update, delete, and keep, from the same plan the synchronization
  uses, without writing anything.)
- The reconciler must be idempotent and tolerate duplicate backend invocations
  (`create` followed by `update`).
- Provider rate limits and partial failures need bounded retries with backoff.
- Drift detection can reuse the same full-zone snapshot path.
