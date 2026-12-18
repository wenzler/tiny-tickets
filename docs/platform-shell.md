# Platform shell, app manifests and Setup hub

Tiny Tickets is moving towards a thin shared shell with independently deployable app/plugin frontends over shared JSON APIs. This document describes the first implemented platform chunk and the boundaries still to be built.

## Implemented: shared shell + manifest catalogue + Setup hub

### App manifests (`config/plugins.json`)

`PluginCatalog` (`src/Services/PluginCatalog.php`) loads the platform manifest catalogue. Each app entry declares:

- identity/navigation: `id`, `kind` (`core` or `workspace`), `label`/`brand`, `version`, `railIcon`, `railShortLabel`, `entryRoute`, `sidebarNote`;
- optional workspace action metadata (`primaryAction`) and `alwaysEnabled` (core apps);
- a `manifest` block with `manifestVersion`, `apiVersion`, `authModel`, `runtime`, `exposedScopes` (the API capabilities the app owns) and `requestedGrants` (cross-app scopes the app intends to consume later, e.g. Scope Crepe requesting `incidents:read` and `problems:read` from Tiny Tickets).

`WorkspacePluginService` now consumes the optional/workspace entries from this catalogue while keeping per-tenant enablement stored in `workspace_plugins.json`. Core Tiny Tickets (`tiny_tickets`) is a first-class app manifest: it is always enabled, cannot be toggled off, and is always present in the rail.

Declared scopes/requested grants are **manifest metadata** for now; enforcement of scoped service tokens and cross-plugin grants is a later platform chunk.

### Application rail and Setup sidebar

- The app rail is now always rendered for authenticated shells: **Tiny Tickets (TT)** core app, each enabled workspace plugin (Scope Crepe SC, Doc Drawer DD), and the **Setup** sprocket icon (`bi-gear-wide-connected`, route `#/platform`).
- `#/platform*` routes render a dedicated Setup sidebar (Overview, Authentication, Apps & plugins, Main app) and a `Setup` topbar context brand, independent of the workspace plugin sidebar.
- Disabled plugins still hide their rail entry, routes and metadata; the Setup entry remains available.

### Setup hub (`#/platform`)

- **Overview** (`#/platform`) — cards summarizing the active authentication handler, enabled apps, the user's main app and active storage capabilities (`json`/`sqlite`, transactions, multi-writer, tenant isolation).
- **Authentication** (`#/platform/auth`) — active handler (`Local accounts` or `LDAP / Active Directory`), shared session/token model summary, available handlers and (for master/tenant admin viewers) non-secret directory details (host/port/encryption/base DN/mapping count). Links to directory settings for master administrators. Secrets/bind passwords are never returned.
- **Apps & plugins** (`#/platform/apps`) — manifest cards showing version, entry route, runtime/auth model, exposed scopes and requested grants, plus Open links and Enable/Disable controls for tenant/master administrators (`WorkspacePluginService`).
- **Main app** (`#/platform/main-app`) — per-user, per-tenant selection of the default app after sign-in. Radio options include the core app and enabled workspace plugins only. Saving calls `PATCH /api/platform/main-app` and refreshes the shell metadata.

### Main-app preference and auth flow

- Preferences are stored per tenant/user in `platform_preferences.json` (`platform_preferences.json` tenant document in SQLite/JSON backends).
- `GET /api/platform/overview`, `GET /api/platform/main-app`, `PATCH /api/platform/main-app` are served by `PlatformModule`/`PlatformController`; metadata contributed to `/api/auth/context` includes `meta.platform.mainApp` (`current`, `entryRoute`, `label`, enabled `options`).
- Root `/`, post-login redirect and already-authenticated `/login` redirects use `mainAppHash()` (`public/assets/js/core/main-app.js`) to open the preferred app route (fallback `#/dashboard`).
- If a preferred workspace app is disabled or unknown, `PlatformService` falls back to the core Tiny Tickets app and removes disabled apps from selectable options.

## Current architecture boundaries

- Authentication remains the existing Tiny Tickets PHP auth layer (local accounts/LDAP-AD directory, PHP session + CSRF for browsers, hashed bearer API tokens for machine clients).
- All app pages continue to use the shared `dataSource` JSON API client and `store.state.meta`; the current deployment is still a single modular backend serving in-shell plugin frontends.
- Plugin manifests declare scopes and requested grants for the next steps but those scopes are not yet enforced by a service-token/token-exchange layer.

## Next platform chunks

1. **Short-lived service/plugin credentials and grants** — expiring/rotating access tokens or client-credential exchange for service principals, per-tenant plugin capability grants/consent UI in Setup, audience/scope validation and audit of acting user + calling app; cross-plugin read APIs (e.g. Scope Crepe consuming incidents/problems via granted JSON endpoints rather than local storage).
2. **Versioned domain API boundary and remote frontend mode** — explicit `/api/v1` contracts/OpenAPI/client SDK, pagination/concurrency/idempotency contracts, authenticated blob/upload endpoints; app frontends served as separately deployable static bundles against the shared API (same-origin/reverse-proxy first, not arbitrary remote iframes).
3. **Stateless multi-frontend runtime and PostgreSQL topology** — shared session/token state, shared rate-limit/cache, object storage for attachments/drawer blobs, single-flight migrations/setup/workers; PostgreSQL primary + HA standby/read replicas via PgBouncer/cluster endpoint (not per-frontend DB-node round-robin), with tenant-aware routing if sharding is ever needed.

## Tests

- PHP (`tests/run.php`): manifest catalogue (core + workspace apps, exposed scopes/requested grants), auth summary default local handler, main-app default/selection/rejection of invalid or disabled apps, metadata contribution/fallback, permission gating.
- DOM (`tests/dom/platform.test.mjs`): always-present rail with TT/enabled plugins/Setup sprocket, Setup sidebar/context and overview, app manifest cards + plugin toggle refresh, main-app radio/save/sidebar refresh + redirect helper, auth LDAP details.
