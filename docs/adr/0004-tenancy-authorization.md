# ADR 0004: Tenancy and Authorization

## Status

Accepted for v1.

## Context

Plesk has administrators, resellers, and customers. The product provides DNS
hosting through external providers. A reseller provides the hosting; the
customer should only manage DNS records.

## Decision

- The extension is available to administrators and resellers only.
- Customers never access the extension and never own provider connections.
- Reseller access is gated by Plesk's native `manage_dns` permission. There is no
  extension-specific permission toggle.
- A connection is owned by one admin or reseller. Connections are not shared or
  inherited between accounts.
- Every domain has one **hosting provider**: its owner if the owner is an admin
  or reseller, otherwise the nearest reseller ancestor, or the administrator.
- Only the hosting provider may bind its own connection to the domain. A
  reseller therefore hosts its customers' domains without sharing its account.
  The customer sees only Plesk DNS records, not the provider, token, or binding.
- A binding is valid only when the connection owner equals the domain's hosting
  provider.
- If the domain moves so that its hosting provider changes, the binding becomes
  `orphaned`; it is not transferred. The provider zone is retained unless an
  authorized cleanup is requested.
- An orphaned binding does not block the new hosting provider. When the new
  hosting provider binds or imports the domain with its own connection, the
  orphaned binding is replaced. The previous hosting provider keeps its
  connection and its provider zone, and can remove the orphaned binding itself.
  Neither account sees the other's connection. (Decided 2026-11-10.)
- If an account that owns connections is removed, or is converted to a
  customer, its connections, their stored credentials, and the bindings that
  used them are removed. Nothing is transferred. Provider zones are kept, and the
  affected domains stay on Plesk DNS until their hosting provider binds them
  again. (Decided 2026-11-10; previously "removed or orphaned".)
- The custom backend resolves the domain owner and re-checks the invariant on
  every invocation.
- Repositories require an actor and enforce scope; UI filtering is not an
  authorization boundary.
- The default administrator scope is its own hosting scope. A server-wide support
  view, if added later, must be explicit and audited.
- An administrator cannot use a reseller-owned connection or take over a
  reseller-hosted domain.

## Consequences

- Customers get a seamless record-management experience with no provider
  credentials or account setup.
- Resellers are the tenant boundary for DNS hosting.
- Customer-created domains default to Plesk DNS until a reseller binds them.
- Domain moves create orphaned bindings rather than silent cross-tenant reuse.
- Tests must cover admin, reseller, orphaned binding, and customer-denied cases.
