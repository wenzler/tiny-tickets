# Platform shell, app manifests and Administration

Tiny Tickets is moving towards a thin shared shell with independently deployable app/plugin frontends over shared JSON APIs. This document describes the first implemented platform chunk and the boundaries still to be built.

## Implemented: shared shell + unified app manifests + Administration hub

### App manifests (`config/plugins.json`)

`PluginCatalog` (`src/Services/PluginCatalog.php`) loads the platform manifest catalogue. Each app entry declares:

- identity/navigation: `id`, `kind` (`app`; `builtIn` marks platform-shipped apps), `label`/`brand`, `version`, `railIcon`, `railShortLabel`, `entryRoute`, `sidebarNote` and optional `primaryAction`;
- ownership declarations: `moduleIds` (backend modules owned by the app), `frontendModules` and `apiPrefixes` (API paths gated by app enablement);
- a `manifest` block with `manifestVersion`, `apiVersion`, `authModel`, `runtime`, `exposedScopes` (the API capabilities the app owns) and `requestedGrants` (cross-app scopes the app intends to consume later, e.g. Scope Crepe requesting `incidents:read` and `problems:read` from Tiny Tickets).

`WorkspacePluginService` now manages enablement for **all** apps in the catalogue — Tiny Tickets (`tiny_tickets`), Scope Crepe, Doc Drawer and Work Plaza (`work_plaza`, self-service portal/approvals at `/plaza` and `/api/plaza`) use the same manifest shape and the same per-tenant enablement store (`workspace_plugins.json`, version 2). Legacy workspace plugin files (which only stored optional plugins) keep Tiny Tickets implicitly enabled until the first v2 save. Every app can be enabled or disabled by tenant/master administrators; disabling an app hides its rail entry, nav/routes and metadata, gates its owned API prefixes centrally with `403 plugin_disabled`, and regenerates main-app fallback.

Declared scopes/requested grants are **manifest metadata** for now; enforcement of scoped service tokens and cross-plugin grants is a later platform chunk.

### Application rail and Administration sidebar

- The app rail is always rendered for authenticated shells: each **enabled app** (Tiny Tickets TT, Scope Crepe SC, Doc Drawer DD — all manifest-driven and toggleable), and for administrators the **Administration** gear (`bi-gear-wide-connected`, route `/admin/overview`). The first-run wizard remains `/setup` only.
- `/admin/*` routes render a dedicated Administration sidebar and `Administration` topbar context brand, independent of workspace sidebars. Administration groups Overview, Installation (master-only Tenants), Tenant administration (Users & roles, Authentication, Workspace settings, Apps & plugins) and Messaging (Mail accounts & delivery agents, Outbox & email log, Notification bindings).
- Administration access is restricted to `core:master_administrator` and `core:tenant_administrator` via `PlatformService::canAccessSetup`, exposed as `meta.platform.canAccessSetup`. Non-admin users never see the Administration gear; `/api/platform/overview` is rejected for them while any app is enabled. Master admin switches tenants inside Administration; tenant admins are fixed to their tenant.
- Disabled plugins still hide their rail entry, routes and metadata; Administration remains available to admins.
- Plugin sidebars (Scope Crepe, Doc Drawer) use a root switcher dropdown in the tree to move between projects/drawers; the sidebar brand link returns to the plugin home. Redundant footer links (`All projects`/`All drawers`, `Setup & plugins`) and duplicate project-card `Overview` buttons are omitted.
- The unauthenticated login page is neutral: it renders `<organisation> - ITSM` from the public session `loginContext` (earliest tenant), lists short summaries of the modules enabled for that tenant, keeps the existing split layout and omits `tt-brand` chrome/marketing copy; product/tenant branding appears only after sign-in.

### Administration (`/admin/overview`)

- **Overview** (`/admin/overview`) — cards summarizing the active authentication handler, enabled apps, shared administration links and active storage capabilities (`json`/`sqlite`, transactions, multi-writer, tenant isolation).
- **Authentication** (`/admin/auth`) — active handler (`Local accounts` or `LDAP / Active Directory`), shared session/token model summary, available handlers and (for master/tenant admin viewers) non-secret directory details (host/port/encryption/base DN/mapping count). Viewers with `canManageDirectory` (master administrators, or tenant administrators with `admin.auth` for their own tenant) can configure/edit and test the directory connection and switch the tenant backend through `PUT /api/tenants/{id}/directory`, `POST /api/tenants/{id}/directory/test` and `POST /api/tenants/{id}/directory/backend`. Switching to LDAP enables the stored directory; switching to local requires selecting an active tenant administrator and setting a new local password, then disables the directory. Secrets/bind passwords are never returned.
- **Apps & plugins** (`/admin/apps`) — manifest cards for every app (including Tiny Tickets) showing status, built-in marker, version, entry route, runtime/auth model, exposed scopes, requested grants and module/API ownership, plus Open links and Enable/Disable controls for tenant/master administrators (`WorkspacePluginService`).
- Reporting workspace includes Service reports, KPI report, Operations and Improvement. KPI reports use bounded `ReportingQueryService` windows, explicit timezone/date/filter parameters, SQL pushdown on SQLite, CSV export and offline snapshot rebuild/verification via `bin/reporting-read-model`; see [`docs/reporting.md`](docs/reporting.md).
- **Personal main app** — lives in the **user menu** (`#tt-user-main-app`): the signed-in user chooses the default app opened after sign-in/root redirect from enabled manifest apps (including Tiny Tickets when enabled). Saving calls `PATCH /api/platform/main-app` and refreshes metadata; disabled apps are not selectable. If every app is disabled the shell falls back to Administration (`/admin/overview`).

### Administration and Messaging

Administration is master/tenant-admin only. Tenant administration covers Users & roles, Authentication (local/LDAP backend switching, directory connection/test, AD group → role mappings), Workspace settings, Apps & enablement and Messaging:

- **Messaging → Mail accounts & delivery agents** — central sender/mailbox identities, capabilities, default flags and agent heartbeats.
- **Messaging → Outbox & email log** — delivery queue, attempts, failures, bounces and retries.
- **Messaging → Notification bindings** — Tiny Tickets default mail account and support-queue mail/inbound bindings ([`/admin/notification-settings`], Tiny Tickets app-owned route in Administration shell).

Tiny Tickets workspace owns its everyday data/configuration: Services (+ New service), Configuration items, DCIM, Customers & contracts, Data management (Categories, Option lists, SLA levels, Service catalogue, Approvals), Teams & groups, Routing rules, Support queues, and Reports (Service reports, Operations, Improvement; `app:tiny_tickets:reports.view` on manager roles). These are delivered through Tiny Tickets APIs owned by the Tiny Tickets manifest and remain gated when Tiny Tickets is disabled.

## Roles, workspace grouping and data approval

- Role and permission IDs are namespaced: kernel roles `core:master_administrator`, `core:tenant_administrator`, `core:message_gateway`; Tiny Tickets roles `app:tiny_tickets:*`; Scope Crepe `app:scope_crepe:*`; Doc Drawer `app:doc_drawer:*`.
- Role hierarchy: `app:tiny_tickets:support_agent` is the frontline engineer role working incidents and service requests in their queues; coordinators are queue-scoped; managers are process owners with tenant-wide visibility/reports; `app:tiny_tickets:service_requester` is the minimal end-user role (create tickets/requests, view own service requests only) with no KCS/change workspace access.
- Removed roles: `service_level_manager`, `data_administrator` (replaced by `data_admin` + `data_manager`), `asset_manager` (replaced by `configuration_manager`), `service_request_user` (merged into `service_requester`). Manager roles receive `app:tiny_tickets:reports.view`.
- Tiny Tickets workspace sidebar: Service desk, Service management (Services with New service, Configuration items, DCIM), Data (Customers & contracts, Data management, Teams & groups, Routing rules, Support queues), Reports (Service reports with selector, Operations, Improvement), Trust. No Projects/other-app links and no `/admin` links.
- All data-management mutations (`/api/categories`, `/api/lists`, `/api/sla-levels`, `/api/customers`, `/api/routing-rules`, `/api/support-queues`, `/api/groups`, `/api/service-catalog`) are staged by `DataChangeService` for submitters without approval rights (`data_admin`/tenant admin) and become live only when a Data Manager (`app:tiny_tickets:data_manager`) approves through `/api/data-changes`; rejection requires a reason. Data Manager/master edits apply directly.
- Demo seeder adds explicit accounts `demo-admin`, `demo-tenant-admin`, `demo-user`, `demo-service-owner`, `demo-project-owner`, `demo-drawer-owner`, `demo-agent`, `demo-data-admin`, `demo-data-manager` (password `demo`).

## Current architecture boundaries

- Authentication remains the existing Tiny Tickets PHP auth layer (local accounts/LDAP-AD directory, PHP session + CSRF for browsers, hashed bearer API tokens for machine clients).
- All app pages continue to use the shared `dataSource` JSON API client and `store.state.meta`; the current deployment is still a single modular backend serving in-shell app frontends. Tiny Tickets now uses the same manifest/enablement/rail/sidebar-header/metadata/API-prefix gating contract as Scope Crepe and Doc Drawer, and shared kernel admin/mail versus Tiny Tickets routing ownership is split (`RoutingRuleModule` + `modules/routing.js`). Tiny Tickets services/repositories are still constructed directly in `App.php` and its storage schema/lifecycle sections are still registered in kernel storage code.
- Plugin manifests declare scopes and requested grants for the next steps but those scopes are not yet enforced by a service-token/token-exchange layer.

## Next platform chunks

1. **Backend app ownership extraction** — move Tiny Tickets service/repository construction, storage collection/schema definitions and tenant transfer/delete/archive sections behind the same app registration/provider contract used by plugins. Kernel admin/mail separation is done; remaining TT-owned admin (routing service wiring) can move behind the TT app provider.
2. **Short-lived service/plugin credentials and grants** — expiring/rotating access tokens or client-credential exchange for service principals, per-tenant plugin capability grants/consent UI in Administration, audience/scope validation and audit of acting user + calling app; cross-plugin read APIs (e.g. Scope Crepe consuming incidents/problems via granted JSON endpoints rather than local storage).
3. **Versioned domain API boundary and remote frontend mode** — explicit `/api/v1` contracts/OpenAPI/client SDK, pagination/concurrency/idempotency contracts, authenticated blob/upload endpoints; app frontends served as separately deployable static bundles against the shared API (same-origin/reverse-proxy first, not arbitrary remote iframes).
4. **Stateless multi-frontend runtime and PostgreSQL topology** — shared session/token state, shared rate-limit/cache, object storage for attachments/drawer blobs, single-flight migrations/setup/workers; PostgreSQL primary + HA standby/read replicas via PgBouncer/cluster endpoint (not per-frontend DB-node round-robin), with tenant-aware routing if sharding is ever needed.

## Tests

- PHP (`tests/run.php`): unified manifest catalogue (Tiny Tickets/Scope Crepe/Doc Drawer, built-in/exposed scopes/requested grants/module/API ownership), auth summary default local handler, shared admin overview entries, main-app default/selection/rejection of invalid or disabled apps, metadata contribution/fallback, Tiny Tickets per-tenant disable/enable with API-prefix and module-meta gating, routing owned by TT while users/groups/mail queues/outbox remain enabled, permission gating.
- DOM (`tests/dom/mail-support.test.mjs`): mail account/agent terminology + capabilities/default badges, Teams & groups kernel form split, Support queues routing/mail-account/inbound modal, Notification settings default/per-queue binding save.
- DOM (`tests/dom/platform.test.mjs` and `tests/dom/administration-workspace.test.mjs`): Administration rail/access restrictions, Messaging grouping and icon fix, role-mapping modal under Authentication, Tiny Tickets workspace grouping (Service desk, Service management, Data, Reports, Trust), New service button, SLA/approvals data management tabs, Reports tt-tree + service selector, app manifest cards + toggle refresh, personal main-app user-menu selection, directory configuration/test/backend switch and local-admin conversion modal, project/drawer sidebar root switchers.
