# Platform shell, app manifests and Administration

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

- The app rail is always rendered for authenticated shells: each **enabled app** (Tiny Tickets TT, Scope Crepe SC, Doc Drawer DD — all manifest-driven and toggleable), and the **Setup** sprocket icon (`bi-gear-wide-connected`, route `/admin/overview`), which is the always-on kernel/setup surface.
- `/admin/*` routes render a dedicated Setup sidebar (Overview, Authentication, Apps & plugins) and a `Setup` topbar context brand, independent of the workspace plugin sidebar; its footer shows a static shared-shell note without a redundant Open link.
- Setup is an administration surface: the sprocket and `/api/platform/overview` are available to master/tenant administrators and shared-admin roles (`PlatformService::canAccessSetup`: `admin.users`, `admin.groups`, `admin.tenants`, `admin.tenant`, `admin.mail`, `admin.notifications`, `admin.auth`), exposed as `meta.platform.canAccessSetup` and `permissions.canAccessSetup`. Non-admin users do not see the Setup sprocket; if every app is disabled, the Setup fallback remains visible and the overview remains readable so the workspace is not blank.
- Disabled plugins still hide their rail entry, routes and metadata; the Setup entry remains available.
- Plugin sidebars (Scope Crepe, Doc Drawer) use a root switcher dropdown in the tree to move between projects/drawers; the sidebar brand link returns to the plugin home. Redundant footer links (`All projects`/`All drawers`, `Setup & plugins`) and duplicate project-card `Overview` buttons are omitted.

### Administration (`/admin/overview`)

- **Overview** (`/admin/overview`) — cards summarizing the active authentication handler, enabled apps, shared administration links and active storage capabilities (`json`/`sqlite`, transactions, multi-writer, tenant isolation).
- **Authentication** (`/admin/auth`) — active handler (`Local accounts` or `LDAP / Active Directory`), shared session/token model summary, available handlers and (for master/tenant admin viewers) non-secret directory details (host/port/encryption/base DN/mapping count). Viewers with `canManageDirectory` (master administrators, or tenant administrators with `admin.auth` for their own tenant) can configure/edit and test the directory connection and switch the tenant backend through `PUT /api/tenants/{id}/directory`, `POST /api/tenants/{id}/directory/test` and `POST /api/tenants/{id}/directory/backend`. Switching to LDAP enables the stored directory; switching to local requires selecting an active tenant administrator and setting a new local password, then disables the directory. Secrets/bind passwords are never returned.
- **Apps & plugins** (`/admin/apps`) — manifest cards for every app (including Tiny Tickets) showing status, built-in marker, version, entry route, runtime/auth model, exposed scopes, requested grants and module/API ownership, plus Open links and Enable/Disable controls for tenant/master administrators (`WorkspacePluginService`).
- **Personal main app** — moved out of Setup into the **user menu** (`#tt-user-main-app`): the signed-in user chooses the default app opened after sign-in/root redirect from enabled manifest apps (including Tiny Tickets when enabled). Saving calls `PATCH /api/platform/main-app` and refreshes metadata; disabled apps are not selectable. If every app is disabled the shell falls back to Setup (`/platform`). The personal preference applies to app usage, not setup administration.

### Shared administration and central mail

The Setup shell owns the shared kernel administration that must remain available even when Tiny Tickets (or every other app) is disabled:

- **Users & roles** (`#/admin/users`) — tenant accounts, role assignments and API tokens.
- **Teams & groups** (`#/admin/groups`) — shared identity/team records (name/code/description/active) used for membership, scoped permissions and app ACLs. Tiny Tickets routing strategies and support-queue behaviour are **not** configured here.
- **Workspace & directory** (`#/admin/tenants`) — organisation settings, tenant transfer and LDAP/AD directory configuration.
- **Mail accounts & delivery agents** (`#/admin/mail`) — central sender/mailbox identities: one email address (From/mailbox), enabled/default flags, outbound/inbound capability, agent heartbeats. Mail accounts are not support queues; SMTP/IMAP credentials stay in agent config. Legacy `/api/mail-queues` paths remain as compatibility aliases alongside `/api/mail-accounts`.
- **Outbox & email log** (`#/admin/notifications`) — the actual delivery queue: queued/leased/sent/failed outbox messages, attempts, failures, bounces and retries.

**Tiny Tickets app administration** (only when the Tiny Tickets app is enabled) owns app-level configuration over these kernel primitives:

- **Support queues** (`#/admin/support-queues`) — support queue identity is a shared Teams & groups record; Tiny Tickets owns its routing strategy, optional linked mail account and inbound eligibility. No support queue is created in Setup.
- **Notification settings** (`#/admin/notification-settings`) — Tiny Tickets chooses its default central mail account and optional per-support-queue mail account/inbound bindings. If unset, resolution falls back to the tenant default mail account then the first enabled outbound account.
- **Routing rules**, **Data management**, **SLA levels**, Assets/DCIM remain Tiny Tickets administration.
- Support-queue groups cannot receive mail from a distinct agent automatically today: the built-in inbound agent skeleton only appends requester replies to existing notification threads; inbound-enabled accounts + support-queue bindings prepare the configuration for future inbound ticket creation.

Administration pages render inside the Administration shell (`/admin/*`) for master and tenant admins. Tiny Tickets workspace routes no longer use `/admin/*`. The Setup sidebar exposes them under **Shared administration**, filtered by the viewer's permissions, and the Setup Overview card lists the available entries. Shared kernel admin entries are not repeated in the Tiny Tickets sidebar: that sidebar only carries Tiny Tickets-owned administration (routing rules, support queues, notification settings, assets/DCIM, data management, SLA). Setup API endpoints for users, groups, tenants, directory, notifications/outbox and mail queues/agents remain ungated when Tiny Tickets is disabled; only Tiny Tickets-owned prefixes (including `/api/routing-rules`) return `403 plugin_disabled`.

Authentication/directory administration is split by permission: master administrators manage any tenant's directory and backend; tenant administrators with `admin.auth` manage only their own tenant's connection, connection test, role mappings and backend switch. `admin.auth` is separate from `admin.users`/`admin.tenant`/`admin.mail` so Setup can later expose narrower auth administration without granting all admin capabilities. Directory overview/detail visibility follows the same permission checks.

Routing rules, support queues and notification settings are explicitly Tiny Tickets-owned: backend routes live in `RoutingRuleModule`, `SupportQueueModule` and `NotificationSettingsModule` (declared in `tiny_tickets.moduleIds`), frontend pages/nav live in `modules/routing.js`, `modules/support-queues.js` and `modules/notification-settings.js` with `app: 'tiny_tickets'`, and their API prefixes are in `tiny_tickets.apiPrefixes`. Disabling Tiny Tickets hides those app surfaces while leaving shared Teams & groups, users and central mail accounts/agents/outbox available.

### Main-app preference and auth flow

- Preferences are stored per tenant/user in `platform_preferences.json` (`platform_preferences.json` tenant document in SQLite/JSON backends).
- `GET /api/platform/overview`, `GET /api/platform/main-app`, `PATCH /api/platform/main-app` are served by `PlatformModule`/`PlatformController`; metadata contributed to `/api/auth/context` includes `meta.platform.mainApp` (`current`, `entryRoute`, `label`, enabled `options`) and `meta.platform.canAccessSetup`. `/api/platform/overview` is gated for non-admin users while any app is enabled (the all-apps-disabled fallback stays readable).
- Root `/`, post-login redirect and already-authenticated `/login` redirects use `mainAppHash()` (`public/assets/js/core/main-app.js`) to open the preferred app route (fallback `#/dashboard`).
- If a preferred app is disabled or unknown, `PlatformService` falls back to the first enabled app in manifest order; if no apps are enabled it returns the Setup fallback (`current: platform`, `entryRoute: /platform`, `fallbackToSetup: true`) and removes disabled apps from selectable options.
- **Backend gating**: `App::handle` maps request paths to manifest `apiPrefixes` and returns `403 plugin_disabled` when the owning app is disabled for the authenticated tenant. `ModuleRegistry::contributeMeta` skips modules owned by disabled apps (`moduleIds`), and frontend `moduleEnabled()`/navigation hide disabled app routes/nav while always keeping Setup reachable. Kernel admin paths (`/admin/users`, `/admin/groups`, `/admin/tenants`, `/admin/mail`, `/admin/notifications`) always use the Setup shell/sidebar and active sprocket; Tiny Tickets-owned admin paths (`/admin/routing`, `/admin/support-queues`, `/admin/notification-settings`) remain gated by the app.

## Roles, workspace grouping and data approval

- Role and permission IDs are namespaced: kernel roles `core:master_administrator`, `core:tenant_administrator`, `core:message_gateway`; Tiny Tickets roles `app:tiny_tickets:*`; Scope Crepe `app:scope_crepe:*`; Doc Drawer `app:doc_drawer:*`.
- Removed roles: `service_level_manager`, `data_administrator` (replaced by `data_admin` + `data_manager`), `asset_manager` (replaced by `configuration_manager`). Manager roles receive `app:tiny_tickets:reports.view`.
- Tiny Tickets workspace sidebar: Service desk, Service management (Services with New service, Configuration items, DCIM), Data (Customers & contracts, Data management, Teams & groups, Routing rules, Support queues), Reports (Service reports with selector, Operations, Improvement), Trust. No Projects/other-app links and no `/admin` links.
- All data-management mutations (`/api/categories`, `/api/lists`, `/api/sla-levels`, `/api/customers`, `/api/routing-rules`, `/api/support-queues`, `/api/groups`) are staged by `DataChangeService` for submitters without approval rights (`data_admin`/tenant admin) and become live only when a Data Manager (`app:tiny_tickets:data_manager`) approves through `/api/data-changes`; rejection requires a reason. Data Manager/master edits apply directly.
- Demo seeder adds explicit accounts `demo-admin`, `demo-tenant-admin`, `demo-user`, `demo-service-owner`, `demo-project-owner`, `demo-drawer-owner`, `demo-data-admin`, `demo-data-manager` (password `demo`).

## Current architecture boundaries

- Authentication remains the existing Tiny Tickets PHP auth layer (local accounts/LDAP-AD directory, PHP session + CSRF for browsers, hashed bearer API tokens for machine clients).
- All app pages continue to use the shared `dataSource` JSON API client and `store.state.meta`; the current deployment is still a single modular backend serving in-shell app frontends. Tiny Tickets now uses the same manifest/enablement/rail/sidebar-header/metadata/API-prefix gating contract as Scope Crepe and Doc Drawer, and shared kernel admin/mail versus Tiny Tickets routing ownership is split (`RoutingRuleModule` + `modules/routing.js`). Tiny Tickets services/repositories are still constructed directly in `App.php` and its storage schema/lifecycle sections are still registered in kernel storage code.
- Plugin manifests declare scopes and requested grants for the next steps but those scopes are not yet enforced by a service-token/token-exchange layer.

## Next platform chunks

1. **Backend app ownership extraction** — move Tiny Tickets service/repository construction, storage collection/schema definitions and tenant transfer/delete/archive sections behind the same app registration/provider contract used by plugins. Kernel admin/mail separation is done; remaining TT-owned admin (routing service wiring) can move behind the TT app provider.
2. **Short-lived service/plugin credentials and grants** — expiring/rotating access tokens or client-credential exchange for service principals, per-tenant plugin capability grants/consent UI in Setup, audience/scope validation and audit of acting user + calling app; cross-plugin read APIs (e.g. Scope Crepe consuming incidents/problems via granted JSON endpoints rather than local storage).
3. **Versioned domain API boundary and remote frontend mode** — explicit `/api/v1` contracts/OpenAPI/client SDK, pagination/concurrency/idempotency contracts, authenticated blob/upload endpoints; app frontends served as separately deployable static bundles against the shared API (same-origin/reverse-proxy first, not arbitrary remote iframes).
4. **Stateless multi-frontend runtime and PostgreSQL topology** — shared session/token state, shared rate-limit/cache, object storage for attachments/drawer blobs, single-flight migrations/setup/workers; PostgreSQL primary + HA standby/read replicas via PgBouncer/cluster endpoint (not per-frontend DB-node round-robin), with tenant-aware routing if sharding is ever needed.

## Tests

- PHP (`tests/run.php`): unified manifest catalogue (Tiny Tickets/Scope Crepe/Doc Drawer, built-in/exposed scopes/requested grants/module/API ownership), auth summary default local handler, shared admin overview entries, main-app default/selection/rejection of invalid or disabled apps, metadata contribution/fallback, Tiny Tickets per-tenant disable/enable with API-prefix and module-meta gating, routing owned by TT while users/groups/mail queues/outbox remain enabled, permission gating.
- DOM (`tests/dom/mail-support.test.mjs`): mail account/agent terminology + capabilities/default badges, Teams & groups kernel form split, Support queues routing/mail-account/inbound modal, Notification settings default/per-queue binding save.
- DOM (`tests/dom/platform.test.mjs`): always-present rail with enabled apps/Setup sprocket, non-admin sprocket hiding with all-apps-disabled fallback, unified toggleable Tiny Tickets rail/metadata gating and Setup fallback, Setup sidebar/context and overview, shared admin/mail links in Setup shell and kernel admin paths active Setup even with TT enabled, no shared-admin duplicates in TT sidebar, no redundant Setup/plugin footer links or self-overview actions, app manifest cards + plugin toggle refresh, personal main-app selection in the user menu updating metadata and redirect helper, auth LDAP details, directory configuration form, connection test, LDAP/local backend switch and local-admin conversion modal, visibility without `admin.auth`, project/drawer sidebar root switchers.
