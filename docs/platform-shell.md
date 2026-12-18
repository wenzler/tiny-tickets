# Platform shell, app manifests and Setup hub

Tiny Tickets is moving towards a thin shared shell with independently deployable app/plugin frontends over shared JSON APIs. This document describes the first implemented platform chunk and the boundaries still to be built.

## Implemented: shared shell + unified app manifests + Setup hub

### App manifests (`config/plugins.json`)

`PluginCatalog` (`src/Services/PluginCatalog.php`) loads the platform manifest catalogue. Each app entry declares:

- identity/navigation: `id`, `kind` (`app`; `builtIn` marks platform-shipped apps), `label`/`brand`, `version`, `railIcon`, `railShortLabel`, `entryRoute`, `sidebarNote` and optional `primaryAction`;
- ownership declarations: `moduleIds` (backend modules owned by the app), `frontendModules` and `apiPrefixes` (API paths gated by app enablement);
- a `manifest` block with `manifestVersion`, `apiVersion`, `authModel`, `runtime`, `exposedScopes` (the API capabilities the app owns) and `requestedGrants` (cross-app scopes the app intends to consume later, e.g. Scope Crepe requesting `incidents:read` and `problems:read` from Tiny Tickets).

`WorkspacePluginService` now manages enablement for **all** apps in the catalogue — Tiny Tickets (`tiny_tickets`), Scope Crepe and Doc Drawer use the same manifest shape and the same per-tenant enablement store (`workspace_plugins.json`, version 2). Legacy workspace plugin files (which only stored optional plugins) keep Tiny Tickets implicitly enabled until the first v2 save. Every app can be enabled or disabled by tenant/master administrators; disabling an app hides its rail entry, nav/routes and metadata, gates its owned API prefixes centrally with `403 plugin_disabled`, and regenerates main-app fallback.

Declared scopes/requested grants are **manifest metadata** for now; enforcement of scoped service tokens and cross-plugin grants is a later platform chunk.

### Application rail and Setup sidebar

- The app rail is always rendered for authenticated shells: each **enabled app** (Tiny Tickets TT, Scope Crepe SC, Doc Drawer DD — all manifest-driven and toggleable), and the **Setup** sprocket icon (`bi-gear-wide-connected`, route `#/platform`), which is the always-on kernel/setup surface.
- `#/platform*` routes render a dedicated Setup sidebar (Overview, Authentication, Apps & plugins, Main app) and a `Setup` topbar context brand, independent of the workspace plugin sidebar.
- Disabled plugins still hide their rail entry, routes and metadata; the Setup entry remains available.

### Setup hub (`#/platform`)

- **Overview** (`#/platform`) — cards summarizing the active authentication handler, enabled apps, the user's main app and active storage capabilities (`json`/`sqlite`, transactions, multi-writer, tenant isolation).
- **Authentication** (`#/platform/auth`) — active handler (`Local accounts` or `LDAP / Active Directory`), shared session/token model summary, available handlers and (for master/tenant admin viewers) non-secret directory details (host/port/encryption/base DN/mapping count). Links to directory settings for master administrators. Secrets/bind passwords are never returned.
- **Apps & plugins** (`#/platform/apps`) — manifest cards for every app (including Tiny Tickets) showing status, built-in marker, version, entry route, runtime/auth model, exposed scopes, requested grants and module/API ownership, plus Open links and Enable/Disable controls for tenant/master administrators (`WorkspacePluginService`).
- **Main app** (`#/platform/main-app`) — per-user, per-tenant selection of the default app after sign-in. Radio options include all enabled apps (including Tiny Tickets when enabled); disabled apps are not selectable. Saving calls `PATCH /api/platform/main-app` and refreshes shell metadata; if every app is disabled the shell falls back to Setup (`/platform`).

### Shared administration and central mail

The Setup shell owns the shared kernel administration that must remain available even when Tiny Tickets (or every other app) is disabled:

- **Users & roles** (`#/admin/users`) — tenant accounts, role assignments and API tokens.
- **Support groups** (`#/admin/groups`) — shared support groups/queues used by routing, ownership and app ACLs.
- **Workspace & directory** (`#/admin/tenants`) — organisation settings, tenant transfer and LDAP/AD directory configuration.
- **Mail queues & agents** (`#/admin/mail`) — central no-reply mail queues mapped to mailbox accounts, agent heartbeats and queue management shared by apps (alongside scheduling/outbox infrastructure, not owned by Tiny Tickets).
- **Email log & outbox** (`#/admin/notifications`) — queued notification outbox, delivery attempts/failures and retries.

These pages render inside the Setup shell (`is-setup-app`, Setup sidebar active) whenever visited, regardless of whether Tiny Tickets is enabled. The Setup sidebar exposes them under **Shared administration**, filtered by the viewer's permissions, and the Setup Overview card lists the available entries. Setup API endpoints for users, groups, tenants, directory, notifications/outbox and mail queues/agents remain ungated when Tiny Tickets is disabled; only Tiny Tickets-owned prefixes (including `/api/routing-rules`) return `403 plugin_disabled`.

Routing rules are explicitly Tiny Tickets-owned: backend routes live in `RoutingRuleModule` (`routing_rules`, declared in `tiny_tickets.moduleIds`), the frontend routing page/nav lives in `modules/routing.js` with `app: 'tiny_tickets'`, and `/api/routing-rules` is in `tiny_tickets.apiPrefixes`. Disabling Tiny Tickets hides routing configuration while leaving shared identity and mail administration available.

### Main-app preference and auth flow

- Preferences are stored per tenant/user in `platform_preferences.json` (`platform_preferences.json` tenant document in SQLite/JSON backends).
- `GET /api/platform/overview`, `GET /api/platform/main-app`, `PATCH /api/platform/main-app` are served by `PlatformModule`/`PlatformController`; metadata contributed to `/api/auth/context` includes `meta.platform.mainApp` (`current`, `entryRoute`, `label`, enabled `options`).
- Root `/`, post-login redirect and already-authenticated `/login` redirects use `mainAppHash()` (`public/assets/js/core/main-app.js`) to open the preferred app route (fallback `#/dashboard`).
- If a preferred app is disabled or unknown, `PlatformService` falls back to the first enabled app in manifest order; if no apps are enabled it returns the Setup fallback (`current: platform`, `entryRoute: /platform`, `fallbackToSetup: true`) and removes disabled apps from selectable options.
- **Backend gating**: `App::handle` maps request paths to manifest `apiPrefixes` and returns `403 plugin_disabled` when the owning app is disabled for the authenticated tenant. `ModuleRegistry::contributeMeta` skips modules owned by disabled apps (`moduleIds`), and frontend `moduleEnabled()`/navigation hide disabled app routes/nav while always keeping Setup reachable. Kernel admin paths (`/admin/users`, `/admin/groups`, `/admin/tenants`, `/admin/mail`, `/admin/notifications`) always use the Setup shell/sidebar and active sprocket; Tiny Tickets-owned admin paths such as `/admin/routing` remain gated by the app.

## Current architecture boundaries

- Authentication remains the existing Tiny Tickets PHP auth layer (local accounts/LDAP-AD directory, PHP session + CSRF for browsers, hashed bearer API tokens for machine clients).
- All app pages continue to use the shared `dataSource` JSON API client and `store.state.meta`; the current deployment is still a single modular backend serving in-shell app frontends. Tiny Tickets now uses the same manifest/enablement/rail/sidebar-header/metadata/API-prefix gating contract as Scope Crepe and Doc Drawer, and shared kernel admin/mail versus Tiny Tickets routing ownership is split (`RoutingRuleModule` + `modules/routing.js`). Tiny Tickets services/repositories are still constructed directly in `App.php` and its storage schema/lifecycle sections are still registered in kernel storage code.
- Plugin manifests declare scopes and requested grants for the next steps but those scopes are not yet enforced by a service-token/token-exchange layer.

## Next platform chunks

1. **Backend app ownership extraction** — move Tiny Tickets service/repository construction, storage collection/schema definitions and tenant transfer/delete/archive sections behind the same app registration/provider contract used by plugins. Kernel admin/mail separation is done; remaining TT-owned admin (notifications/mail templates/routing service wiring) can move behind the TT app provider.
2. **Short-lived service/plugin credentials and grants** — expiring/rotating access tokens or client-credential exchange for service principals, per-tenant plugin capability grants/consent UI in Setup, audience/scope validation and audit of acting user + calling app; cross-plugin read APIs (e.g. Scope Crepe consuming incidents/problems via granted JSON endpoints rather than local storage).
3. **Versioned domain API boundary and remote frontend mode** — explicit `/api/v1` contracts/OpenAPI/client SDK, pagination/concurrency/idempotency contracts, authenticated blob/upload endpoints; app frontends served as separately deployable static bundles against the shared API (same-origin/reverse-proxy first, not arbitrary remote iframes).
4. **Stateless multi-frontend runtime and PostgreSQL topology** — shared session/token state, shared rate-limit/cache, object storage for attachments/drawer blobs, single-flight migrations/setup/workers; PostgreSQL primary + HA standby/read replicas via PgBouncer/cluster endpoint (not per-frontend DB-node round-robin), with tenant-aware routing if sharding is ever needed.

## Tests

- PHP (`tests/run.php`): unified manifest catalogue (Tiny Tickets/Scope Crepe/Doc Drawer, built-in/exposed scopes/requested grants/module/API ownership), auth summary default local handler, shared admin overview entries, main-app default/selection/rejection of invalid or disabled apps, metadata contribution/fallback, Tiny Tickets per-tenant disable/enable with API-prefix and module-meta gating, routing owned by TT while users/groups/mail queues/outbox remain enabled, permission gating.
- DOM (`tests/dom/platform.test.mjs`): always-present rail with enabled apps/Setup sprocket, unified toggleable Tiny Tickets rail/metadata gating and Setup fallback, Setup sidebar/context and overview, shared admin/mail links in Setup shell and kernel admin paths active Setup even with TT enabled, app manifest cards + plugin toggle refresh, main-app radio/save/sidebar refresh + redirect helper, auth LDAP details.
