# Roles, scopes and per-tenant directories

Tiny Tickets uses BMC Helix-inspired role names and **scoped role assignments** rather than a single flat role per user.

## Role catalog

Roles are capability bundles defined in `config/itsm.json`. Users can hold several assignments at once; permissions across all assignments are additive (no implicit deny rules).

| Role | Typical scope | Summary |
| --- | --- | --- |
| `master_administrator` | Global/active tenant | Owns the installation; only this role creates tenants, configures per-tenant LDAP/AD connections, appoints/revokes tenant administrators and manages master administrators. Wildcard permissions. |
| `tenant_administrator` | Tenant | Fills and administers one tenant: local users/roles/password management, support groups, CIs, routing, mail queues, tenant settings. Cannot create tenants or grant tenant/master administrator. |
| `incident_manager` | Tenant / queue / CI | Sees every incident in their assignment scope, manages CIs/assets, routing, groups and email outbox visibility. |
| `incident_coordinator` | Tenant / queue / CI | Works incidents within scope (update, assign, internal notes, internal link), relates CIs to incidents. |
| `change_manager` | Tenant / queue / CI | Approves/rejects changes in scope (four-eyes: creators cannot approve their own), manages change process and full change visibility. |
| `change_coordinator` | Tenant / queue / CI | Creates/coordinates changes in scope, submits for approval, records implementation; full change visibility without approval rights. |
| `asset_manager` | Tenant / queue / CI | Registers, updates, decommissions and reactivates CIs in scope. |
| `message_gateway` | Tenant | Application role for `bin/mail-agent` API tokens (`mail.agent`). |
| `ci_discovery` | Tenant | Application role for CI discovery/autoregistration tokens (`ci.register` and `ci.updateAny`, further restricted by token type). |
| `service_requester` | Tenant | Self-service portal user: reports incidents, follows up on their own tickets; CI ownership still grants My CIs / basic change views. |

Legacy role keys (`master_admin`, `tenant_admin`, `manager`, `agent`, `change_agent`, `requester`) are accepted on input and automatically mapped to the canonical ids.

## Scoped assignments

A role assignment is `{role, scopeType, scopeId}` with `scopeType`:

- `tenant` — whole active tenant (`scopeId` null)
- `queue` — a support group / support queue (`scopeId` = group id)
- `ci` — a specific configuration item (`scopeId` = asset id)

Examples:

- `incident_coordinator` at `queue:Network Team` — can view/update/comment on incidents routed to Network Team only; cannot see another queue's incidents.
- `asset_manager` at `ci:CI-000001` — can update/decommission that CI only; other CIs are 404/hidden.
- `change_manager` at `ci:CI-000001` — approves changes affecting that CI in scope, still blocked from approving their own change.
- `service_requester` at `tenant` plus `incident_manager` at `queue:Service Desk` — combines self-service creation with queue management.

`AuthContextDTO` exposes both capability checks (`can`) and scoped checks (`tenantCan`, `allowsScoped`, `scopedQueueIds`, `scopedCiIds`); services apply scope predicates to lists and object actions. Tenant-wide roles behave as before.

## Local accounts, LDAP/AD and the setup wizard

- The first-run wizard asks for **Authentication source: Local accounts or LDAP / Active Directory**. If LDAP is chosen, host/port/encryption/TLS verification/base DN/bind DN/bind password/user filter are collected and stored for the first tenant. The master administrator account remains a local break-glass account with a hashed password in `secrets.json`.
- Local accounts are stored in `data/secrets.json` with `password_hash()` digests. Tenant administrators manage local users/roles/passwords inside their tenant (they cannot grant `tenant_administrator` or `master_administrator`).
- Per-tenant LDAP/AD configuration is stored in `data/tenant_directories.json`; the bind password is encrypted at rest with AES-256-GCM using the application secret. Only master administrators can create/change the directory connection; tenant administrators can read a sanitized view and look up/provision directory users once configured.
- Directory users are provisioned into `secrets.json` with `authSource: "ldap"`, `externalId` (directory DN), no local password hash, and role assignments. Sign-in and HTTP Basic/Apache Basic verification route LDAP users through the tenant's directory simple-bind authentication (`CredentialVerifier` → `DirectoryService` → `LdapClient`), while local users use their password hash. LDAP transport supports LDAPS/StartTLS (pure PHP BER client; no PHP ldap extension needed) and simple bind/search.
- Master administrators appoint tenant administrators: when the backend is LDAP the master configures the AD/LDAP connection, looks up the directory user (**Users & roles → Add from directory**), provisions them, and assigns the `tenant_administrator` role. Tenant administrators then fill in tenant data.
- Basic authentication (`Authorization: Basic` / Apache `REMOTE_USER` + `CGIPassAuth On`) remains an authentication helper: it verifies against the same backend (local hash or LDAP bind). Apache can additionally use LDAP to fence access to the application before Tiny Tickets sees credentials.

## API tokens

Any user can have hashed API tokens (managed from **Users & roles → API tokens** by the user or an administrator). Tokens authenticate with `Authorization: Bearer tt_…`, are bound to the owning user's tenant and inherit the user's roles, optionally restricted by token type:

| Token type | Abilities | Notes |
| --- | --- | --- |
| `full` | Inherits all user role permissions | For trusted integrations. |
| `mail_gateway` | `mail.agent` | Requires the user to hold `message_gateway`; used by `bin/mail-agent`. |
| `ci_register` | `ci.register` | Requires `ci_discovery` (or equivalent) capability; register new CIs only. |
| `ci_register_update` | `ci.register`, `ci.updateAny` | Requires `ci_discovery`; register and update any CI but not decommission. |

Bearer-token requests do not need a session or CSRF token (tokens are not ambient browser cookies). Only the SHA-256 token hash, token metadata and last-used timestamp are stored; the plaintext token is shown once at creation and never returned by user list/detail endpoints.
