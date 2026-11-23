# ADR 0001: Provider-Agnostic Core

## Status

Accepted for the spike.

## Context

The product starts with Cloudflare but must support additional DNS providers.
Provider-specific models must not leak into the core domain or Plesk
integration.

## Decision

Use a ports-and-adapters architecture:

- `Domain` contains DNS-standard value objects and records.
- `Port` contains provider contracts and credential contracts.
- `Application` contains use cases such as connection verification, zone
  binding, and reconciliation planning.
- `Provider\Cloudflare` is an adapter that maps Cloudflare's API to the ports.
- `Infrastructure\Plesk` maps Plesk's DNS backend contract and UI to the
  application.

Rules:

- `Domain` depends on no framework, provider, or Plesk code.
- `Application` depends on `Domain` and `Port` only.
- Provider adapters depend on `Domain` and `Port`; they never depend on Plesk.
- Plesk infrastructure depends on `Application`, `Domain`, and `Port`.
- No Cloudflare type may appear outside `Provider\Cloudflare`.
- No `pm_*` type may appear in `Domain`, `Port`, or `Application`.

The provider contract is capability-driven. It exposes supported record types,
zone creation/import support, TTL policy, and optional record options such as
proxying. Provider-specific credential fields are described by a credential
schema, so the UI can render a new provider without core changes.

## Consequences

- A fake provider must pass the same contract test suite as Cloudflare.
- Adding a provider must not require core changes.
- Boundary violations are build failures, enforced by deptrac and PHPStan.
- Some provider-specific features will be exposed as generic capabilities.
