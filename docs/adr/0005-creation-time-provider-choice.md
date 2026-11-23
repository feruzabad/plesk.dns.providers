# ADR 0005: Creation-Time Provider Choice

## Status

Accepted for v1.

## Context

The Add Domain and Add Subscription forms let an administrator or reseller
choose a provider connection for the domain being created. The domain does not
exist yet, so the choice is stored as a pending intent and applied when the
custom DNS backend first sees the new zone.

The first implementation stored the intent per hosting provider only. It bound
the next domain that hosting provider created within ten minutes, and a bind
that failed after the intent was claimed left no trace outside the panel log.

## Decision

- An intent is tied to the zone name of the domain being created and to the
  hosting provider that made the choice. It is used only for that zone, and only
  when that client is the domain's hosting provider.
- The zone name is read from the form data Plesk validates the sub-form with.
  If the name cannot be determined, no intent is stored and the domain stays on
  Plesk DNS. An unnamed intent is never stored.
- An intent is attempted once. A newer choice for the same zone replaces the
  older one.
- A failed bind marks the intent as failed with the provider's error. It is not
  retried automatically.
- The choice does not bind a provider zone that already exists when its first
  synchronization would delete or change records there: nobody can confirm
  that while Plesk creates the domain. The intent fails with that reason, and
  the hosting provider binds the domain with a confirmation or imports the
  zone. (Decided 2026-11-22.)
- The failure is shown to the hosting provider on the extension's domain list
  and domain page while the domain is unbound.
- A failure is removed when the domain is bound, when the domain is deleted, or
  after thirty days. An unused intent is removed after one day.

## Consequences

- A choice can no longer bind an unrelated domain.
- A choice made by an administrator for a domain that ends up hosted by a
  reseller is ignored; the reseller binds the domain with its own connection.
- Transient provider failures at creation time need a manual bind. This keeps
  the flow predictable and avoids repeated provider calls on every DNS change.
- The extension depends on the field names of Plesk's creation forms. A renamed
  field disables the creation-time choice but nothing else; manual binding is
  unaffected.
