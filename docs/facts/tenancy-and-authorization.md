# Tenancy and Authorization

Observed on Plesk Obsidian 18.0.82.2.

## Product scope

The extension is for **administrators and resellers only**.

Customers/end users do not use the extension. They continue to manage DNS
records through Plesk's normal DNS interface. The provider that hosts the zone is
transparent to them: they manage records, not where DNS is hosted.

A customer who wants their own external DNS provider can move their nameservers
outside Plesk. That is outside this product.

## Plesk model

Plesk stores accounts in `clients`:

| Column | Meaning |
| --- | --- |
| `id` | Client ID |
| `login` | Login name |
| `type` | `admin`, `reseller`, or `client` |
| `parent_id` | Owning client ID; `0` for the administrator |

Domains store their owner in `domains.cl_id`.

Example hierarchy:

```text
admin (id 1, parent 0)
├── reseller1 (id 2, parent 1)
│   └── customer2 (id 4, parent 2)
└── customer1 (id 3, parent 1)
```

## Access rule

- Administrator: allowed for its own hosting scope.
- Reseller: allowed when it has Plesk's native `manage_dns` permission.
- Customer: never allowed, regardless of permissions.

There is no extension-specific "enable DNS provider" permission.

Observed on Plesk 18.0.82: `pm_Client::hasPermission('manage_dns')` returned
false for a reseller when called without a domain context, even though the
reseller plan granted it. The permission is resolved from the reseller's
`clients.perm_id` and the `Permissions` table instead.

## Hosting provider

Every domain has exactly one **hosting provider**:

- If the domain owner is an administrator or reseller, the hosting provider is
  the owner.
- If the domain owner is a customer, the hosting provider is the nearest
  ancestor of type `reseller`; if there is none, it is the administrator.

Examples:

| Domain owner | Nearest reseller | Hosting provider |
| --- | --- | --- |
| `admin` | n/a | `admin` |
| `reseller1` | itself | `reseller1` |
| `customer1` (parent admin) | none | `admin` |
| `customer2` (parent reseller1) | `reseller1` | `reseller1` |

Only the hosting provider may bind a connection to the domain. This is how a
reseller provides DNS hosting to its customers without sharing accounts.

## Own-account isolation

- A provider connection is owned by exactly one admin or reseller client.
- Every actor sees only connections owned by that actor.
- There is no connection sharing between resellers.
- There is no inheritance of connections when accounts or domains move.
- A reseller cannot use another reseller's connection.
- An administrator cannot use a reseller-owned connection.
- An administrator cannot take over a domain hosted by a reseller.

## Reseller-hosted customer domains

A reseller may bind its own connection to a customer domain whose hosting
provider is that reseller.

Rules:

- The reseller creates the binding; the customer never sees or controls it.
- The customer continues to manage DNS records in Plesk.
- The customer does not see the connection, provider, token, or sync status.
- The customer cannot unbind or switch the provider.
- The reseller sees the binding and its sync status.
- A domain created by a customer stays on Plesk DNS until its hosting provider
  binds it explicitly.
- The Add Domain/Subscription form hook is shown only to administrators and
  resellers. Customer forms never offer a provider choice.

## Moving domains and accounts

- If a domain moves so that its hosting provider changes, the binding becomes
  `orphaned`. It is not transferred or inherited.
- The new hosting provider must bind the domain using its own connection.
- Binding or importing as the new hosting provider replaces the orphaned
  binding. Until then the new hosting provider sees the domain as "not bound",
  with a note that a previous connection no longer applies.
- The previous hosting provider sees the binding in a separate list of domains
  it no longer hosts and can remove it. Sync and proxy controls are not offered.
- A binding counts as superseded when the account that manages it is no longer
  the domain's hosting provider. This is evaluated when needed, not read from
  the stored status.
- The provider zone is retained unless an authorized cleanup is requested.
- If a reseller account is removed, its connections, their encrypted
  credentials, and the bindings that used them are removed. They are not
  transferred to another reseller. Provider zones are kept.

## Account removal

Observed on Plesk 18.0.82.2:

- Plesk delivers `reseller_delete` and `client_delete` to an extension's
  `plib/library/EventListener.php` a few seconds after the account is removed,
  from a CLI process. The `clients` row is already gone at that point.
- A listener file in `plib/hooks/` is never loaded.
- The listener removes every connection whose owner no longer exists or is no
  longer an administrator or reseller. The five-minute scheduled task runs the
  same cleanup as a safety net.
- Validated live: a reseller-owned connection and its credential row were gone
  one second after `plesk bin reseller --remove`; the administrator's connection
  and binding were untouched. Before the listener was loaded correctly, the
  scheduled task removed a leftover connection on its next run.
- `plesk bin reseller --convert-to-customer` fires no delete event. It fires
  `smb_user_update`, `client_guid_update`, `client_status_update`,
  `client_update`, and `reseller_permissions_update`. The listener therefore
  also runs the cleanup on `client_update`.
- Validated live: a reseller with its own connection had bound `2951453.xyz`.
  After the conversion the connection, its credential row, and the binding
  were removed (by the scheduled task two minutes later, before the listener
  reacted to `client_update`; within four seconds afterwards). The domain
  stayed on Plesk DNS and the provider zone was kept.
- Validated live at the use-case level: after the domain moved to the reseller,
  the administrator removed its own left-behind binding
  (`UnbindDomain` as the previous hosting provider), and the reseller then
  bound the domain. In the browser, the administrator's page for the moved
  domain showed "No longer hosted by this account"; "Unbind" removed the
  binding and kept the provider zone.

Validated live on Plesk 18.0.82.2 by moving `2951453.xyz` to a temporary
reseller and back with `plesk bin subscription --change-owner`:

- The move itself triggered the DNS backend, which marked the binding
  `orphaned` immediately.
- The administrator saw the binding under "domains this account no longer
  hosts"; the reseller saw the domain as "not bound" with the replacement note.
- Binding as the reseller replaced the administrator's binding; the first
  synchronization changed nothing at the provider. Moving the domain back and
  binding as the administrator replaced the reseller's binding the same way.

## Backend behavior

The custom DNS backend runs as `root` without a panel session. It must:

1. Resolve the domain and its owner from Plesk state.
2. Compute the hosting provider.
3. Resolve the binding for the domain.
4. Verify that the binding's connection owner is the hosting provider.
5. If valid, sync using that connection's credentials.
6. If not, mark the binding orphaned, stop syncing, and record the state.

## UI visibility

- Extension navigation and controllers use `_accessLevel = ['admin', 'reseller']`.
- Reseller pages show the reseller's own connections and domains it hosts.
- Administrator pages show the administrator's own connections and domains it
  hosts. The default is **not** a server-wide view over reseller connections.
- Customer pages do not show the extension.
- No UI filtering is used as the authorization boundary; repositories enforce
  actor scope.

## Open decisions

- Whether to add a separate, audited server-admin support view later. The v1
  default is strict hosting-provider isolation.
