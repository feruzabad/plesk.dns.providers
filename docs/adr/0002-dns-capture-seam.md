# ADR 0002: DNS Capture Seam

## Status

Accepted for the spike; revisit if the global backend constraint becomes a
blocker.

## Context

Plesk offers two ways to observe DNS changes:

1. A server-wide custom DNS backend script.
2. Event handlers for individual DNS events.

The extension needs reliable, per-zone desired state for reconciliation and must
support opt-in domains and multiple providers.

## Decision

Use the custom DNS backend as the primary zone-state source. Use event handlers
only for lifecycle or invalidation signals if needed.

Reasons:

- The backend receives the complete zone and SOA on every change.
- Record-level events do not provide enough state for reliable reconciliation.
- Full-zone reconciliation is idempotent and can recover from missed events.
- The backend is the documented integration path for third-party DNS.

The extension will route each zone internally:

- If the domain has an active provider binding, reconcile it.
- Otherwise, acknowledge the command without touching a provider.

## Consequences

- Only one custom DNS backend can be active per server. The extension must
  detect and clearly report conflicts with other DNS integrations.
- Enabling the backend affects all zones, even those not bound to a provider.
- Install, disable, upgrade, and uninstall must explicitly manage the backend
  registration and restore Plesk's default state.
- A failed provider call must not corrupt Plesk's local DNS state. Error
  reporting and retry behavior need a dedicated sync-state design.

## Open questions

- Resolved 2026-11-11: Plesk keeps running the registered backend of a
  disabled extension, so the backend checks the extension's state itself and
  does not synchronize while it is disabled (ADR 0003).
- Can the backend be safely restored if another integration was active before
  installation?
- How should expected provider failures be surfaced without producing noisy
  panel errors?
