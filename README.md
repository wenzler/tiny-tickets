# Tiny Tickets

Tiny Tickets is a small, self-hosted ITSM incident ticketing web application. It is built with PHP 8 (no Composer dependencies) and a vanilla ES-module browser UI (no build step) using locally bundled Bootstrap 5.3, Bootstrap Table, Bootstrap Icons and jQuery. All state lives in JSON files in a protected `data/` directory; there is no database server to run.

## Overview and features

- **Data-driven ITSM process.** Statuses, workflow transitions, priorities, the impact/urgency priority matrix, categories, channels, resolution codes, roles, permissions, SLA targets and routing strategies are defined in `config/itsm.json` and read by both backend and frontend.
- **Incident handling.** Report incidents, derive priority from a 3×3 impact/urgency matrix, mark major incidents (forced to `critical` / P1), assign to a support group and agent, work through an enforced workflow, add public replies or internal notes, resolve with a code and notes, close, reopen and cancel.
- **SLA clocks.** Response and resolution due dates are snapshotted from the priority policy. The first public staff reply (or resolving the incident) stops the response clock. `on_hold` pauses only the resolution clock; reopening a resolved or closed incident adds back the time spent waiting. Cancelled incidents never count as breached.
- **Routing rules.** Ordered, first-match-wins rules match on category, priority, channel and title/description keywords (`all` or `any`). A matched rule targets a support group using `group_default` (defer to the group's configured default), `round_robin`, `least_load` or `queue` (no auto-assignment). Missing or inactive target groups are skipped. A non-mutating routing preview is available in the admin UI.
- **Multi-tenancy.** One installation can host multiple tenants. Every query and mutation is scoped to the signed-in user's active tenant; only master administrators can create tenants or switch tenant context.
- **Users, roles and groups.** Users live in `data/secrets.json` with one or more roles — `master_admin`, `tenant_admin`, `change_manager`, `manager`, `change_agent`, `agent`, `requester` — plus support-group membership. A user can combine roles (for example `agent` + `change_agent`); permissions are merged and enforced on every API request.
- **Pluggable authentication (Basic, Apache Basic, future LDAP).** Interactive login verifies passwords against the hashes in `secrets.json`. The same password verifier backs HTTP Basic authentication (`Authorization: Basic …`), which also supports Apache Basic Auth when Apache sets `REMOTE_USER` and forwards the password (`CGIPassAuth On`): the Basic password must match the Tiny Tickets password in `secrets.json`. Providers implement `Auth\AuthProviderInterface` and are registered in `App::makeAuthManager()`, so LDAP/AD can be added without touching controllers or the UI.
- **ITIL change management.** Change requests with type, risk, impact, category, schedule window, affected CIs, implementation/rollback/test plans and an audit timeline. Workflow: draft → submitted → approved/rejected (four-eyes approval by a `change_manager`, creators cannot approve/reject their own changes) → in_progress → completed/failed; draft/submitted/approved can be cancelled. **Collision handling** blocks approval and start of overlapping or concurrent changes on shared CIs. The overview groups changes into **Current / Upcoming / Past**. Change roles (`change_agent`, `change_manager`) and master admins see everything in full; CI owners get detailed CI data in **My CIs** and basic information about approved/past changes affecting only their own CIs.
- **GDPR-conscious email.** Requester notifications are queued in an outbox and delivered via a pluggable transport. Emails are minimal, never include internal notes, resolution notes, assignee names, priority, SLA data or routing details, and every message carries an unsubscribe link and a link to the privacy page.
- **Basic asset management (CMDB).** Configuration items (CIs) for **services**, **software** and **servers** with common ITIL attributes (CI number, name, type, lifecycle status, criticality, environment, owner, support group, location, go-live/end-of-support/review dates, notes) and a few type-specific fields (service hours/availability; vendor/version/licence details; hostname/IP/OS/model/serial/asset tag). Incidents can be linked to one or more CIs from the incident form, and CIs can be **decommissioned** with a recorded reason and timestamp (blocked while open incidents remain linked, historical links kept, reversible by reactivation).
- **Dark mode by default** with a persistent light-mode toggle.
- **Data-driven JSON forms.** Form layouts, validation hints, options and conditional visibility come from `config/forms/*.json` and are rendered in the browser by `ui/form-renderer.js`.
- **JavaScript-assembled UI.** The server returns only a minimal HTML shell; navigation, pages, tables, modals and the shell are assembled in the browser from ES modules.
- **No demo data.** A fresh installation is empty until the setup wizard runs.

## Quick start

Requirements:

- PHP 8.1 or newer (tested on PHP 8.3) with the `json`, `session`, `openssl` and `mbstring` extensions.
- A writable data directory (created automatically on first run).

From the project root:

```sh
php -S 127.0.0.1:8080 -t public public/router.php
```

Open <http://127.0.0.1:8080>. The setup wizard creates the first tenant, the first support group and the master administrator account, and generates the application secret. There is no default login and no seeded data.

Notes:

- `data/` is created automatically if missing and must be writable by the PHP process. By default it is `<project>/data`; override it with `TINY_TICKETS_DATA_DIR`.
- `data/` sits **outside** the public web root (`public/`). Keep it that way.
- On Apache, set the document root to `public/`, or alias/map `public/` under a subdirectory. `public/.htaccess` has no hard-coded `RewriteBase`: it serves existing files directly and rewrites everything else to `index.php` relative to the install directory. `public/router.php` does the equivalent for PHP's built-in server.
- `data/.htaccess` denies web access to the data directory as defence in depth for misconfigured hosts, but the primary protection is keeping `data/` out of the web root.

### Installing in a subdirectory

Tiny Tickets supports being served from a URL prefix such as `https://example.org/tickets/` without rebuilding the frontend. The front controller detects the prefix from `SCRIPT_NAME` (for example `/tickets/index.php` → `/tickets`), strips it before API routing, emits it in the HTML shell so the SPA calls `/tickets/api/...`, and uses it for `/tickets/assets/...` and auto-detected email links. Override detection with `TINY_TICKETS_BASE_PATH=/tickets` if a reverse proxy rewrites paths in an unusual way.

Typical Apache alias setup:

```apache
Alias /tickets /var/www/tiny-tickets/public
<Directory /var/www/tiny-tickets/public>
    AllowOverride All
    Require all granted
</Directory>
```

If your Apache setup requires an explicit rewrite prefix, set `RewriteBase /tickets/` in `public/.htaccess` (or the equivalent virtual-host configuration). When `TINY_TICKETS_URL` is used for email links, include the prefix too: `https://example.org/tickets`.

## Configuration

Runtime settings live in `config/config.php` and can be overridden with environment variables.

| Variable | Default | Purpose |
| --- | --- | --- |
| `TINY_TICKETS_DATA_DIR` | `<project>/data` | Directory for all JSON data, locks and logs. |
| `TINY_TICKETS_URL` | auto-detected | Public base URL used to build links in emails, including any subdirectory prefix (for example `https://tickets.example.org/tickets`). |
| `TINY_TICKETS_BASE_PATH` | auto-detected | URL path prefix when installed in a subdirectory (for example `/tickets`). Detected from `SCRIPT_NAME`; set explicitly if routing is rewritten unusually. |
| `TINY_TICKETS_DEBUG` | `false` | When true, HTTP 500 responses include exception class, message, file and line in `error.details`. |
| `TINY_TICKETS_AUTH_BASIC` | `true` | Enable HTTP Basic / Apache Basic authentication verified against `secrets.json` passwords. Set to `0` to disable it. |
| `TINY_TICKETS_AUTH_BASIC_REALM` | `Tiny Tickets` | Realm name used in the `WWW-Authenticate: Basic` challenge on invalid Basic credentials. |
| `TINY_TICKETS_MAIL_TRANSPORT` | `log` | `log`, `mail` or `smtp`. Unknown values fall back to `log`. |
| `TINY_TICKETS_MAIL_FROM` | `no-reply@tiny-tickets.local` | Sender address. |
| `TINY_TICKETS_MAIL_FROM_NAME` | `Tiny Tickets` | Sender display name. |
| `TINY_TICKETS_SMTP_HOST` | `127.0.0.1` | SMTP server hostname. |
| `TINY_TICKETS_SMTP_PORT` | `587` | SMTP server port. |
| `TINY_TICKETS_SMTP_ENCRYPTION` | `tls` | `ssl` (implicit TLS), `tls` (STARTTLS) or `none`. |
| `TINY_TICKETS_SMTP_USERNAME` | empty | Enables `AUTH LOGIN` when non-empty. |
| `TINY_TICKETS_SMTP_PASSWORD` | empty | Password for `AUTH LOGIN`. |
| `TINY_TICKETS_SMTP_TIMEOUT` | `10` | Socket timeout in seconds. |

Mail transports:

- **`log` (default, for development):** writes each message as one JSON line to `data/mail.log` and marks it sent with transport `log`. It never contacts a network service.
- **`mail`:** hands the message to PHP's `mail()` function.
- **`smtp`:** dependency-free SMTP client supporting `ssl://` (implicit TLS), STARTTLS (`tls`), unencrypted relays (`none`) and `AUTH LOGIN` when a username is configured.

If `TINY_TICKETS_URL` is empty, the base URL for email links is detected from the request (`Host` header, HTTPS / `X-Forwarded-Proto` and the detected subdirectory base path). Set `TINY_TICKETS_URL` explicitly in production so email links are always correct.

## Authentication providers (Basic, Apache, future LDAP)

All authentication paths end in `secrets.json`:

- **Interactive login:** `POST /api/auth/login` verifies the email/password with `LocalPasswordVerifier` (`password_verify` against `secrets.json`) and establishes a session + CSRF token.
- **HTTP Basic:** send `Authorization: Basic base64(email:password)` (for example `curl -u user@example.org:password`). `BasicAuthProvider` resolves the user by email, verifies the password against `secrets.json` and establishes the same session/CSRF flow as the login form. Invalid credentials return `401 invalid_basic_credentials` with a `WWW-Authenticate: Basic` challenge. Basic attempts share the same login throttling as the form.
- **Apache Basic Auth:** when Apache performs Basic authentication it sets `REMOTE_USER`. Tiny Tickets accepts that request only when Apache also forwards the Basic credentials (`CGIPassAuth On` or an equivalent rule so `Authorization` / `PHP_AUTH_USER` reaches PHP), `REMOTE_USER` equals the Basic username, and the Basic password still matches `secrets.json`. This guarantees that an Apache htpasswd password that differs from the Tiny Tickets password is rejected. Use the user's email address as the Apache username.

Example Apache virtual host fragment:

```apache
<Directory /var/www/tiny-tickets/public>
    AuthType Basic
    AuthName "Tiny Tickets"
    AuthBasicProvider file
    AuthUserFile /etc/apache2/tiny-tickets.htpasswd
    Require valid-user
    CGIPassAuth On
</Directory>
```

The htpasswd file is only Apache's first gate; Tiny Tickets re-verifies the forwarded Basic password against `secrets.json`, so both must contain the same password. Add `Alias /tickets /var/www/tiny-tickets/public` above the `<Directory>` block to serve the same install under a subdirectory. For the SPA to complete the CSRF-protected flow after Apache authentication, the browser's Basic credentials are sent with the API requests (`fetch` on the same origin) and the app establishes its normal session cookie. Direct non-browser API clients using Basic should use a cookie jar and the CSRF token from `/api/auth/session` or `/api/auth/context` for mutating requests.

**Architecture / adding LDAP later:** `src/Auth/AuthProviderInterface.php` defines `name()`, `credentialsFingerprint(Request)` (a non-secret fingerprint used to avoid re-hashing the password on every request inside the same session) and `authenticate(Request): ?UserDTO`. `AuthManager` holds providers in order; `BasicAuthProvider` is registered in `App::makeAuthManager()`. A future `LdapAuthProvider` only needs to implement that interface, map the LDAP identity to a `secrets.json` user (or provision one) and be added in `makeAuthManager()`; sessions, CSRF, throttling, roles and the UI remain unchanged. The provider architecture is deliberately request-based so reverse-proxy/SSO headers and Basic credentials use the same pipeline.

Basic authentication is disabled when `TINY_TICKETS_AUTH_BASIC=0`. Always serve Basic authentication over HTTPS.

## Architecture

```text
config/
  config.php            runtime configuration and environment variables
  itsm.json             data-driven ITSM definitions (statuses, matrix, roles, permissions, SLA)
  forms/*.json          data-driven form templates (tickets, assets, decommission, changes, users, groups, routing, tenant, setup)
public/                 web root
  index.php             front controller: security headers, HTML shell, /api dispatch
  router.php            router script for the PHP built-in server
  .htaccess             Apache rewrite to index.php
  assets/
    css/app.css
    js/
      app.js            browser entry point and routes
      theme-init.js     applies saved theme before first paint
      core/             dom, http, router, store, theme
      data/             data-source.js (HttpDataSource), index.js (shared dataSource)
      dto/definitions.js  JSDoc DTO shapes
      transformers/     view-models.js (DTOs -> view models)
      ui/               form-renderer, table, modal, shell, page-error, ticket-widgets
      pages/            one module per page (includes assets.js, changes.js, change-new.js, change-detail.js)
      config/navigation.js  permission-filtered sidebar definition
    vendor/             locally bundled Bootstrap, Bootstrap Table, Bootstrap Icons, jQuery
src/                    PSR-4-style namespace TinyTickets (src/Autoload.php)
  App.php               composition root: wires repositories, services, controllers, routes and auth providers
  Auth/                 AuthProviderInterface, AuthManager, BasicAuthProvider, LocalPasswordVerifier
  Contracts/            repository and mail transport interfaces
  Data/Json/            JsonFileStore and JSON repositories
  Dto/                  typed data transfer objects
  Transformers/         output/input transformers (tickets, assets, changes, users, groups, ...)
  Services/             Auth, Setup, Ticket, Sla, Group, User, Tenant, RoutingRule,
                        Asset, Change, Notification, Privacy, Meta, LoginThrottle
  Routing/RoutingEngine.php
  Mail/                 Mailer, MimeMessage and Log/Php/Smtp transports + templates
  Controllers/          thin HTTP controllers
  Core/                 Request, Response, Router, Session, HttpException
  Support/              Dates, Html, Ids, Input, ItsmConfig
tests/run.php           dependency-free test suite
docs/                   roadmap / design notes (problem management for next release)
data/                   runtime JSON documents, locks, mail log (not web-served)
```

**Backend layering**

1. **Contracts** (`src/Contracts`) define persistence and mail interfaces: `UserRepositoryInterface`, `TenantRepositoryInterface`, `GroupRepositoryInterface`, `AssetRepositoryInterface`, `TicketRepositoryInterface`, `ChangeRepositoryInterface`, `RoutingRuleRepositoryInterface`, `OutboxRepositoryInterface`, `SequenceRepositoryInterface`, `MailTransportInterface`.
2. **Data/Json repositories** implement those interfaces over `JsonFileStore`. The store guards every file with a sibling `.lock` file (`flock` shared for reads, exclusive for mutations), writes to a temporary file and replaces the target atomically with `rename()`.
3. **DTOs** (`src/Dto`) carry typed aggregates between layers.
4. **Transformers** (`src/Transformers`) convert DTOs to API view models (output) and normalise raw create/update input (`TicketInputTransformer`, `AssetInputTransformer`, `ChangeInputTransformer`). Presentation labels, SLA state, capability flags and full/basic visibility filtering are computed here.
5. **Services** (`src/Services`) hold business rules: workflow, SLA, routing (`Routing/RoutingEngine`), access scopes, setup, authentication and providers (`Auth/`), asset/CMDB lifecycle, change approval and collision handling, notifications and privacy. Mail transports live in `src/Mail`.
6. **Controllers** are thin: they authenticate, read the request, call a service/transformer and return `Response::json()`.

**Browser layering**

- `assets/js/data/index.js` creates the shared `HttpClient` and exports `dataSource = new HttpDataSource(http)`. This is the **only** place pages fetch from; they never call `fetch()` directly.
- `assets/js/data/data-source.js` defines `HttpDataSource` with one method per backend operation (for example `listTickets`, `getTicket`, `updateTicket`, `addComment`, `testRouting`, `unsubscribe`).
- `core/` provides HTML escaping and toasts (`dom.js`), JSON HTTP + CSRF + error normalisation (`http.js`), hash routing (`router.js`), session/permission state (`store.js`) and theme handling (`theme.js`).
- `dto/definitions.js` holds JSDoc typedefs kept in sync with the PHP DTOs; `transformers/view-models.js` turns DTOs into display models.
- `ui/form-renderer.js` renders JSON form templates, `ui/table.js` wraps bootstrap-table, `ui/modal.js` provides dialogs, `ui/shell.js` builds authenticated and public layouts, and `pages/*.js` implement each screen. `config/navigation.js` defines the sidebar; it is filtered by permissions.

**Replacing the backend or frontend**

- **Backend:** implement the `src/Contracts/*` interfaces with another storage or mail backend, then rewire the corresponding lines in the composition root `src/App.php` (repositories and `makeMailTransport`). Services, controllers and the API shape stay unchanged.
- **Frontend:** implement a class with the same methods as `HttpDataSource` and export it as `dataSource` from `public/assets/js/data/index.js`. Pages and UI components need no changes.

## Data files

Everything is stored in the data directory (`data/` by default). Each JSON file is a document with a `version` field and a sibling `.lock` file. Files are written with mode `0660`; `secrets.json` is restricted to `0600` on POSIX hosts.

| File | Contents |
| --- | --- |
| `secrets.json` | Application secret and user database (not web-served). |
| `tenants.json` | Tenant records: id, name, slug, support email, timezone, brand colour, timestamps. |
| `groups.json` | Support groups: id, tenantId, name, code, description, email, routing strategy/cursor, active flag. |
| `assets.json` | Configuration items (services, software, servers): ITIL attributes, type-specific fields, lifecycle status and decommission record. |
| `changes.json` | Change requests: classification, plans, schedule window, affected `assetIds`, workflow status, approval/implementation/cancellation fields and audit events. |
| `tickets.json` | Incident aggregates including requester details and email preference, classification, assignment, linked `assetIds`, SLA state, comments and timeline events. |
| `routing_rules.json` | Ordered routing rules with match mode, conditions, target group and assignment strategy. |
| `outbox.json` | Queued, sent and failed email records with recipient, subject, bodies, attempts, transport and error. |
| `counters.json` | Per-tenant ticket, configuration item and change counters (references look like `INC-000001`, `CI-000001` and `CHG-000001`). |
| `rate_limits.json` | Hashed sign-in throttle buckets (keyed by hash of IP + email). |
| `mail.log` | JSON-line output of the `log` mail transport, including full recipient address, subject and text body. |

`secrets.json` schema:

```json
{
  "version": 1,
  "app": {
    "initialized": true,
    "appSecret": "<64 hex characters>",
    "setupCompletedAt": "2026-01-01T00:00:00.000Z"
  },
  "users": [
    {
      "id": "usr_…",
      "tenantId": "ten_…",
      "name": "Alex Morgan",
      "email": "alex@example.org",
      "title": "",
      "passwordHash": "<password_hash() digest>",
      "roles": ["master_admin"],
      "groupIds": ["grp_…"],
      "active": true,
      "createdAt": "…",
      "updatedAt": "…",
      "lastLoginAt": null
    }
  ]
}
```

The file holds password hashes (not plaintext passwords), role assignments and support-group memberships, plus the application secret used to sign unsubscribe tokens. It lives outside `public/` and is never served by the web server. `data/.htaccess` additionally denies all access if a host is misconfigured. Plaintext passwords are never stored, and the API never returns `passwordHash`.

## ITSM rules

All values below come from `config/itsm.json`.

### Statuses and workflow

Statuses: `new`, `assigned`, `in_progress`, `on_hold`, `resolved`, `closed`, `cancelled`. Active statuses (counted as open on the dashboard) are `new`, `assigned`, `in_progress`, `on_hold`.

| From | Allowed next statuses |
| --- | --- |
| `new` | `assigned`, `in_progress`, `cancelled` |
| `assigned` | `in_progress`, `on_hold`, `cancelled` |
| `in_progress` | `on_hold`, `resolved`, `cancelled` |
| `on_hold` | `in_progress`, `resolved`, `cancelled` |
| `resolved` | `closed`, `in_progress` (reopen) |
| `closed` | `in_progress` (reopen) |
| `cancelled` | none (terminal; no updates or comments) |

Additional rules:

- Assigning a group or assignee to a `new` incident moves it to `assigned` automatically.
- Moving to `resolved` or `closed` requires a resolution code and resolution notes (at least 5 characters).
- Reopening (`resolved`/`closed` → `in_progress`) clears `resolvedAt`, `closedAt`, the resolution code and notes. Resolution details can be corrected while the incident stays resolved or closed.
- A requester's public reply on a `resolved` or `closed` incident automatically reopens it to `in_progress` (internal notes and staff replies do not).
- Updates may include `version`; if it does not match the stored ticket version the API returns `409 version_conflict`.

### Configuration items (asset management)

Basic CMDB records are stored in `assets.json`. Every CI has a per-tenant human number (`CI-000001`, …), a stable `ciNumber`, a tenant id and these common ITIL-style attributes:

| Attribute | Notes |
| --- | --- |
| CI name and description | Required name (2–120 chars) and optional description. |
| CI type | `service`, `software` or `server` (from `assetTypes` in `config/itsm.json`). |
| Lifecycle status | `planned`, `active`, `maintenance` or `decommissioned` (from `assetLifecycleStatuses`). New CIs default to `active`. `decommissioned` can only be set through the decommission action. |
| Business criticality | `critical`, `high`, `medium` or `low`. |
| Environment | `production`, `staging`, `test`, `development` or `disaster_recovery`. |
| Ownership & support | Optional CI owner (a user in the tenant) and support group. |
| Location | Optional physical or logical location. |
| Governance dates | Optional `goLiveDate`, `endOfSupportDate` (cannot precede go-live) and `reviewDate` (`YYYY-MM-DD`). |
| Notes | Optional free-text notes (2,000 chars). |

Type-specific fields (fields that do not apply to a CI's type are cleared when its type changes):

- **Service:** service hours, availability target.
- **Software:** vendor, version, licence type (`commercial`, `open_source`, `saas`, `freeware`, `internal`, `other`), licence count (0–1,000,000) and licence expiry.
- **Server:** hostname/FQDN, IPv4/IPv6 address, operating system, vendor/manufacturer, model, serial number and a tenant-unique asset tag.

Incident links and decommission rules:

- Staff roles with `tickets.update` can relate an incident to zero, one or more CIs in the incident create/edit form. Requesters cannot link CIs through the API. Linked CIs are shown in the incident sidebar as summaries (name, CI number, type, lifecycle and criticality) and `ci_links_changed` audit events (staff-only) record added/removed links.
- Decommissioned CIs are hidden from new incident links, cannot be linked to new incidents, cannot be edited and cannot be decommissioned again. Existing links to them are kept and labelled “Decommissioned”.
- `POST /api/assets/{id}/decommission` requires a reason (3–500 chars), records `decommissionedAt`, `decommissionReason` and `decommissionedById`, and is refused with `409 asset_in_use` while any incident in an active status (`new`, `assigned`, `in_progress`, `on_hold`) is linked to the CI. Resolved, closed and cancelled incidents do not block decommissioning.
- `POST /api/assets/{id}/reactivate` returns a decommissioned CI to `active` and clears the decommission record (the previous reason is not retained).
- The asset register page (`#/admin/assets`) supports type/lifecycle/criticality/environment filters, a detail view with linked incidents (scoped to the viewer's incident access), and decommission/reactivate actions.
- Incident email notifications do not include linked CIs.

### Change management

Changes live in `changes.json` and get per-tenant references (`CHG-000001`, …). Fields: title, description (what is changing), reason for change, type (`standard`, `normal`, `emergency`), risk (`low`, `medium`, `high`, `critical`), impact (`low`, `medium`, `high`), category, planned start/end (stored in UTC), affected CIs (`assetIds`, at least one), implementation plan, rollback/back-out plan, test plan. Implementation, rollback and test plans are required (10–5,000 characters each). Draft/submitted/rejected changes can be edited; approved, in-progress and past changes are read-only. Editing a rejected change returns it to draft for resubmission.

**Workflow and approval**

| From | Action | To | Who / notes |
| --- | --- | --- | --- |
| — | Create | `draft` | `changes.manage` (change_agent, change_manager, master_admin). |
| `draft` / `rejected` | Submit (`POST /api/changes/{id}/submit`) | `submitted` | `changes.manage`. Clears any previous decision. |
| `submitted` | Approve (`POST /api/changes/{id}/approve`) | `approved` | `changes.approve` (change_manager, master_admin), **not the creator**, and only when there are no collisions. Optional note up to 500 chars. |
| `submitted` | Reject (`POST /api/changes/{id}/reject`, `{reason}`) | `rejected` | `changes.approve`, **not the creator**. Reason 3–500 chars required. |
| `submitted` | Edit (`PATCH`) | `submitted` | `changes.manage`; useful to resolve collisions before approval. |
| `approved` | Start (`POST /api/changes/{id}/start`) | `in_progress` | `changes.manage`; blocked while collisions exist. |
| `in_progress` | Complete (`POST /api/changes/{id}/complete`, `{outcome, implementationNotes?}`) | `completed` or `failed` | `changes.manage`; `outcome` is `completed` or `failed` (failed/rolled back). Notes up to 2,000 chars. |
| `draft` / `submitted` / `approved` | Cancel (`POST /api/changes/{id}/cancel`, `{reason}`) | `cancelled` | `changes.manage`; reason 3–500 chars required. |

`changes.manage` is granted to `change_agent`, `change_manager` and (by wildcard) `master_admin`. `changes.approve` is granted to `change_manager` and `master_admin`. Change requests can be created by change roles without giving those users incident or asset-management permissions; existing agents can simply be given an additional `change_agent` role.

**Collision handling**

- Every active change is checked against other changes in `approved` or `in_progress` status that share at least one affected CI, excluding itself.
- If the other change is `in_progress`, it collides regardless of planned windows (`reason: in_progress`).
- If the other change is `approved` and the planned windows overlap (`startA < endB && startB < endA`), it collides (`reason: overlap`).
- Drafts, submitted, approved and in-progress changes show a live collision list/count on the overview and detail pages. **Approval and start return `409 change_collision`** with the collision list in `error.details.collisions` while any collision remains. Editing a submitted change (for example moving its window or changing CIs) updates the collision check immediately. Once the conflicting change is cancelled or moves to a past status, the block clears.
- Collisions are scoped per tenant and use the stored UTC timestamps.

**Overview: Current / Upcoming / Past**

`GET /api/changes` returns `{scope, ownedCiCount, current, upcoming, past, counts}`:

- **Current:** `in_progress`.
- **Upcoming:** `draft`, `submitted`, `approved` (sorted by planned start ascending).
- **Past:** `completed`, `failed`, `rejected`, `cancelled` (sorted by planned start descending).

Full-scope users (`changes.viewAll`) see every change with creator, type, status, risk, impact, schedule window, affected CIs, collision count and links to the detail page. The overview includes Current / Upcoming / Past / Collisions counters.

**Who sees what**

- **Full (`changes.viewAll`):** `change_agent`, `change_manager`, `master_admin` — all changes, full detail: description, reason, plans, schedule, affected CIs, approval/implementation/cancellation info, collision list, capability flags and audit timeline (`change_created`, `change_updated`, `change_submitted`, `change_approved`, `change_rejected`, `change_started`, `change_completed`, `change_failed`, `change_cancelled`).
- **Basic for CI owners (everyone else, based on ownership rather than role):** a user who is recorded as `ownerId` on an affected CI sees `approved`, `in_progress`, `completed` and `failed` changes affecting **their own CIs only**. The basic projection exposes reference, title, description, reason, type, status, risk, impact label, planned start/end and only the owned affected CIs. It never includes implementation/rollback/test plans, approvals, decisions, collision data, audit events or other CIs. Draft, submitted, rejected and cancelled changes are hidden from CI owners. The **My CI changes** overview uses the same Current / Upcoming / Past grouping.
- **My CIs:** users without `assets.view` who own CIs get a read-only **My CIs** page with detailed CI information (lifecycle, classification, environment, location, linked incidents within their scope) and no edit/decommission actions. Staff with `assets.view` use the full Assets & CIs page. CI owners can be any tenant user, including requesters.

### Priority matrix

Priority is derived from impact (rows) and urgency (columns):

| Impact \ Urgency | High | Medium | Low |
| --- | --- | --- | --- |
| **High** | `critical` | `high` | `medium` |
| **Medium** | `high` | `medium` | `low` |
| **Low** | `medium` | `low` | `low` |

`majorIncident: true` forces priority to `critical` (P1) regardless of the matrix.

### SLA policy

SLA clocks use calendar time, 24/7, with no business-hours calendar.

| Priority | Label | Response target | Resolution target |
| --- | --- | --- | --- |
| `critical` | P1 · Critical | 15 minutes | 240 minutes (4 hours) |
| `high` | P2 · High | 30 minutes | 480 minutes (8 hours) |
| `medium` | P3 · Medium | 120 minutes | 1440 minutes (24 hours) |
| `low` | P4 · Low | 480 minutes | 2880 minutes (48 hours) |

- Targets are copied onto the ticket when it is created.
- The first public reply from staff (a user with `tickets.update`) stops the response clock; resolving or closing also stops it if it has not already been stopped.
- Moving to `on_hold` pauses only the resolution clock. Leaving `on_hold` adds the paused duration to the resolution due date.
- Reopening adds the time spent `resolved` or `closed` back to the resolution due date, so waiting on the requester does not count against SLA.
- Changing priority recalculates both targets from `createdAt`, preserving accumulated paused time.
- Cancelled incidents are never reported as breached; their resolution state is `cancelled`.
- A pending resolution is flagged `atRisk` when it is not paused and the remaining time is at most the larger of 15 minutes or 20% of the resolution target.

### Roles and capabilities

Permissions from `config/itsm.json`:

| Permission | master_admin | tenant_admin | change_manager | manager | change_agent | agent | requester |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Wildcard `*` | yes | | | | | | |
| `tickets.viewAll` | yes | yes | | yes | | | |
| `tickets.viewGroup` | yes | yes | | yes | | yes | |
| `tickets.create` | yes | yes | | yes | | yes | yes |
| `tickets.createOnBehalf` | yes | yes | | yes | | yes | |
| `tickets.update` | yes | yes | | yes | | yes | |
| `tickets.assign` | yes | yes | | yes | | yes | |
| `tickets.commentInternal` | yes | yes | | yes | | yes | |
| `admin.users` | yes | yes | | | | | |
| `admin.groups` | yes | yes | | yes | | | |
| `admin.routing` | yes | yes | | yes | | | |
| `admin.notifications` | yes | yes | | yes | | | |
| `admin.tenant` | yes | yes | | | | | |
| `admin.tenants` | yes | | | | | | |
| `assets.view` | yes | yes | | yes | | yes | |
| `assets.manage` | yes | yes | | yes | | | |
| `changes.viewBasic` | yes | yes | | yes | | yes | yes |
| `changes.viewAll` | yes | | yes | | yes | | |
| `changes.manage` | yes | | yes | | yes | | |
| `changes.approve` | yes | | yes | | | | |

Users may hold **multiple roles** at once (`roles` array in `secrets.json`); effective permissions are the union of each role's permissions. For example, assigning `agent` + `change_agent` gives normal incident/asset access plus full change management, and assigning `agent` + `change_manager` additionally grants approval rights. Only master administrators can grant or revoke `master_admin`; nobody can change their own roles or deactivate themselves; the last active master administrator cannot be demoted or deactivated. Tenant admins (and other non-master users) cannot assign `master_admin`. The UI Users & roles form uses a role checkbox group and displays all role badges.

The master administrator has wildcard permission and is the only role that can create tenants, switch tenant context, or create/edit master administrators. Change roles have no incident or asset-management permissions unless combined with `agent`/`manager`/etc.; CI-owner access (My CIs and basic affecting-change information) is ownership-based and available to any role, including requesters. Any authenticated user can add a public reply to an incident they can access; only staff roles with `tickets.commentInternal` can add internal notes.

Visibility scope:

- **`tickets.viewAll`** (master_admin, tenant_admin, manager): every incident in the active tenant.
- **Agent scope** (`tickets.viewGroup` or `tickets.update` without `viewAll`): incidents assigned to them, routed to one of their support groups, logged by them (`reportedById`, e.g. an agent reporting on behalf of a walk-in requester), or whose requester email matches their own.
- **Everyone else** (requesters): only incidents whose requester email matches their own login email.
- Comments and timeline events marked internal are stripped from responses for users without `tickets.commentInternal`.
- **Configuration items:** `assets.view` (master_admin, tenant_admin, manager, agent) can open the full asset register and link CIs to incidents; `assets.manage` (master_admin, tenant_admin, manager) can register, edit, decommission and reactivate CIs. Users without `assets.view` only see CIs they own (`GET /api/assets` is filtered to owned CIs; `GET /api/assets/{id}` is 404 for unowned CIs); if they own at least one CI, the **My CIs** page gives them detailed read-only CI information. Requesters receive no full asset inventory metadata, but can see CI summaries linked to their own incidents and basic change information for CIs they own.
- **Changes:** full visibility requires `changes.viewAll`; without it, only approved/in-progress/completed/failed changes affecting CIs the user owns are returned, and only in the basic projection. Change management actions require `changes.manage`; approval/rejection requires `changes.approve` and a different user from the creator.
- **Tenant isolation:** all repository lookups and list filters are keyed by the active tenant id. Tenant admins cannot read or modify another tenant's incidents or settings.

## Email and GDPR

Email is sent only to the incident requester (no CC/BCC), only when the ticket's `notifyRequester` flag is true and the address is a valid email. Emails are queued in `outbox.json` and delivery is attempted immediately; failures are recorded with status `failed` and can be retried manually.

**What triggers an email**

- A new incident (when the requester is subscribed).
- A status change on the incident (including resolved, closed, cancelled, on hold and reopened).
- A public reply added by someone other than the requester. Internal notes are never emailed, and requesters are never emailed about their own replies.

**What emails never include**

- Internal notes or internal resolution notes.
- Assignee names, priority, SLA data, routing rule names or decisions, linked configuration items, or other incidents.
- Tracking pixels, remote images, rewritten links or marketing content. The HTML and plain-text templates use only inline content and local links.

Each email contains the tenant/service-desk identity, ticket number and title, current status, a link to the portal, a link to the privacy page (`#/privacy`) and a personal unsubscribe link. Outbox list responses and timeline entries show masked recipient addresses; the full address remains in `outbox.json` and, for the `log` transport, `data/mail.log`.

**Outbox and retry**

Messages are stored as `queued`, `sent` or `failed` with attempt count, transport and error text. There is no automatic background retry in v1. A user with `admin.notifications` can retry a failed (or queued) message from the Email log page via `POST /api/notifications/{id}/retry`; retrying an already-sent message returns `409 already_sent`.

**Unsubscribe flow**

1. The email links to `/#/unsubscribe?token=…`.
2. Opening the page only shows a confirmation card; GET never changes anything (safe for link scanners).
3. Confirming sends `POST /api/privacy/unsubscribe` with the token (CSRF-protected like other POST requests).
4. On success, `notifyRequester` is set to `false` for that requester on that incident, an `email_unsubscribed` event is added to the ticket timeline, and further emails for the incident are suppressed. Calling it again is safe and reports `alreadyUnsubscribed: true`.

The token is `base64url(tenantId|ticketId)` followed by `.` and an HMAC-SHA256 signature using the `appSecret` from `secrets.json`. It contains only internal IDs and no personal data, and cannot be forged without the secret.

**Privacy page and retention**

`/#/privacy` is a public page (also linked from emails) explaining what is stored, where it lives, what emails contain, requester choices and retention. Tiny Tickets does not automatically purge incidents, outbox messages or `mail.log` in v1; retention and deletion are operator-managed. `mail.log` contains full recipient addresses and message bodies, so protect and rotate it accordingly.

## API reference

Base path: `/api`. Requests and responses are JSON. Authentication uses the PHP session cookie (`tiny_tickets_sid`; `HttpOnly`, `SameSite=Lax`, `Secure` over HTTPS). Mutating requests (`POST`, `PATCH`, `PUT`, `DELETE`) require the header `X-CSRF-Token` matching the session's token (returned by `/api/auth/session`, `/api/setup/status` and auth context responses). Requests without a session return `401`; failed CSRF returns `403 csrf_failed`.

Before setup is complete, every endpoint except `GET /api/health`, `GET /api/setup/status`, `POST /api/setup/complete`, `GET /api/auth/session` and `GET /api/meta/forms/setup` returns `428 setup_required`.

Response envelopes:

- Single resource: `{"data": …}`
- List/table: `{"total": 0, "rows": []}` (bootstrap-table compatible)
- Error: `{"error": {"code": "…", "message": "…", "details": …}}`

Validation errors use HTTP 422, code `validation_failed`, with `details.fields` mapping field names to messages.

### Endpoints

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/api/health` | Public status, app name, version and server time. |
| GET | `/api/setup/status` | Whether initialised, CSRF token, app name, supported timezones. |
| POST | `/api/setup/complete` | One-time wizard: creates tenant, first group, master admin, app secret; signs the admin in. |
| GET | `/api/auth/session` | `{initialized, authenticated, csrfToken}`. |
| POST | `/api/auth/login` | Email and password; session regenerated. Throttled. |
| POST | `/api/auth/logout` | Destroys the session. |
| GET | `/api/auth/context` | Current user, active tenant, permissions, accessible tenants (master only) and `meta` bundle. |
| POST | `/api/auth/switch-tenant` | Master administrator only; sets active tenant. |
| GET | `/api/meta/forms/{name}` | Form template JSON. Setup template is public only before setup; all others need a session. |
| GET | `/api/tickets` | Scoped, paginated list. Query: `offset`, `limit` (max 100), `sort`, `order`, `search`, `status`, `priority`, `category`, `groupId`, `assetId`, `assigneeId` (`me` allowed), `unassigned`, `majorIncident`. |
| POST | `/api/tickets` | Create incident (requires `tickets.create`). Derives priority, applies routing, starts SLA clocks, queues acknowledgement email. Staff may pass `assetIds` (CI ids) to relate services/software/servers; decommissioned CIs are rejected. |
| GET | `/api/tickets/dashboard` | Scoped statistics, recent incidents, SLA attention list and the caller's open incidents. |
| GET | `/api/tickets/{id}` | Full incident detail with visible comments, timeline, SLA state, allowed transitions and capability flags. |
| PATCH | `/api/tickets/{id}` | Partial update (requires `tickets.update`); optional `version` for optimistic concurrency; staff may change `assetIds` (existing links to decommissioned CIs may be kept, new ones are rejected). |
| POST | `/api/tickets/{id}/comments` | Add public reply or internal note (`tickets.commentInternal` required for internal). |
| GET | `/api/changes` | Grouped change overview `{scope, ownedCiCount, current, upcoming, past, counts}`. Full for `changes.viewAll`; basic owner-limited projection otherwise. |
| POST | `/api/changes` | Create a draft change (`changes.manage`). Required: title, description, reason, type, risk, impact, category, plannedStart/End (UTC ISO), at least one affected `assetIds`, implementationPlan, rollbackPlan, testPlan. |
| GET | `/api/changes/{id}` | Full change detail incl. plans, approvals, collisions, events and permissions (`changes.viewAll`), or basic owner projection for approved/past changes affecting owned CIs; otherwise `404 change_not_found`. |
| PATCH | `/api/changes/{id}` | Edit a draft, submitted or rejected change (`changes.manage`); editing a rejected change returns it to draft. Past/approved/in-progress changes return `409 change_not_editable`. |
| POST | `/api/changes/{id}/submit` | Submit draft/rejected change for approval (`changes.manage`). |
| POST | `/api/changes/{id}/approve` | Approve a submitted change (`changes.approve`, not the creator, no collisions); optional `{note}` up to 500 chars. Returns `409 change_collision` with `details.collisions` when blocked. |
| POST | `/api/changes/{id}/reject` | Reject a submitted change (`changes.approve`, not the creator) with `{reason}` (3–500 chars). |
| POST | `/api/changes/{id}/start` | Move an approved change to `in_progress` (`changes.manage`); blocked with `409 change_collision` while collisions remain. |
| POST | `/api/changes/{id}/complete` | Record implementation outcome (`changes.manage`, status `in_progress`): `{outcome: "completed"|"failed", implementationNotes?}`. |
| POST | `/api/changes/{id}/cancel` | Cancel a draft/submitted/approved change (`changes.manage`) with `{reason}` (3–500 chars). |
| GET | `/api/assets` | List tenant configuration items with owner/group names, capability flags and linked incident counts (`assets.view`). |
| POST | `/api/assets` | Register a service, software or server CI (`assets.manage`); allocates a per-tenant `CI-000001` number. |
| GET | `/api/assets/{id}` | CI detail plus `linkedIncidents` (resolved with the caller's incident scope) and `linkedTotal` (`assets.view`). |
| PATCH | `/api/assets/{id}` | Partial update of a non-decommissioned CI (`assets.manage`); changing type clears non-applicable fields. |
| POST | `/api/assets/{id}/decommission` | Retire a CI with `{reason}`; `409 asset_in_use` while open incidents are linked, `409 asset_decommissioned` for edits (`assets.manage`). |
| POST | `/api/assets/{id}/reactivate` | Return a decommissioned CI to `active` and clear the decommission record (`assets.manage`). |
| GET | `/api/groups` | List tenant support groups (`tickets.update` or `admin.groups`). |
| POST | `/api/groups` | Create group (`admin.groups`). |
| PATCH | `/api/groups/{id}` | Update group (`admin.groups`). |
| DELETE | `/api/groups/{id}` | Deactivate group (`admin.groups`). |
| GET | `/api/users` | List tenant users (`admin.users`). |
| POST | `/api/users` | Create user (`admin.users`). |
| PATCH | `/api/users/{id}` | Update user (`admin.users`). |
| DELETE | `/api/users/{id}` | Deactivate user (`admin.users`). |
| GET | `/api/routing-rules` | List tenant rules (`admin.routing`). |
| POST | `/api/routing-rules` | Create rule (`admin.routing`). |
| POST | `/api/routing-rules/test` | Preview matching rule for hypothetical values; mutates nothing (`admin.routing`). |
| PATCH | `/api/routing-rules/{id}` | Update rule (`admin.routing`). |
| DELETE | `/api/routing-rules/{id}` | Delete rule (`admin.routing`). |
| GET | `/api/tenants` | Master admin sees all tenants; a user with `admin.tenant` sees only their own. |
| POST | `/api/tenants` | Create tenant (master administrator only). |
| PATCH | `/api/tenants/{id}` | Update tenant (master administrator, or `admin.tenant` for own tenant). |
| GET | `/api/notifications` | Outbox list with masked recipients; query `offset`, `limit`, `sort`, `order`, `search` (`admin.notifications`). |
| POST | `/api/notifications/{id}/retry` | Retry a non-sent message (`admin.notifications`). |
| POST | `/api/privacy/unsubscribe` | Public (session + CSRF still required); body `{token}`; withdraws email updates for the incident. |

Successful creates return `201`. Common error codes include `setup_required` (428), `validation_failed` (422), `invalid_credentials` / `unauthorized` / `invalid_basic_credentials` / `basic_credentials_missing` (401), `forbidden` / `cannot_approve_own_change` (403), `csrf_failed` (403), `login_throttled` (429), `version_conflict` (409), `already_sent` (409), `ticket_cancelled` (409), `asset_in_use` / `asset_decommissioned` / `already_decommissioned` / `asset_not_decommissioned` (409), `change_collision` / `change_not_editable` / `change_not_submittable` / `change_not_pending_approval` / `change_not_approved` / `change_not_in_progress` / `change_not_cancellable` (409), `ticket_not_found` / `asset_not_found` / `change_not_found` (404) and `server_error` (500).

## Testing

```sh
php tests/run.php
```

The suite is dependency-free and runs against a temporary data directory, so it never modifies `data/`. It currently contains 54 tests covering:

- Setup validation, first-run initialisation, `secrets.json` hashing/permissions, setup lock-out.
- Users, roles, master-admin safeguards, password policy, duplicate email rejection, `passwordHash` omission from API output.
- Support groups, routing rule validation/order, routing preview (no cursor mutation), round-robin, least-load (via `group_default`) and queue routing, and major-incident P1.
- Ticket creation, derived priority and SLA targets, workflow enforcement, requester/agent/manager visibility scopes (including agents retaining access to incidents they reported), filtering, search and pagination.
- Internal notes vs public replies, email content privacy (no internal or resolution notes), on-hold pause, priority changes while on hold (no double-counted pause), reopen extension, requester reply auto-reopen, SLA recalculation, version conflicts.
- Unsubscribe suppression and timeline visibility.
- Multi-tenant isolation and tenant context switching, dashboard scoping, outbox masking and retry rules, input helper normalisation.
- Asset management: CI numbering, service/software/server fields, validation (asset tag uniqueness, IP, dates, licence counts, forbidden direct `decommissioned` status), type-change field cleanup, incident linking/filtering and requester restrictions, staff-only CI audit events, decommission blocking with open incidents, required reason, read-only decommissioned state, historical links, reactivation, asset permissions, owner-scoped CI access (My CIs) and tenant isolation.
- Authentication providers: Basic auth against `secrets.json` password hashes, credential fingerprints, `WWW-Authenticate` challenges, Apache `REMOTE_USER` matching and password re-verification, missing forwarded password rejection, inactive users, and the provider-to-session/CSRF flow.
- Multi-role users and change management: role union (`agent` + `change_agent`), tenant-admin restrictions on `master_admin`, change validation (plans, schedule order, CI existence/decommissioned CIs), change roles, full overview/detail vs owner-basic projection (only approved/past changes and only owned CIs), approval by `change_manager`, creator self-approval rejection, rejection/edit-to-draft/resubmit, cancellation, start/complete/fail, collision detection (`overlap` and `in_progress`) blocking approval and start until resolved, Current/Upcoming/Past buckets, and tenant isolation.
- Subdirectory installs: base-path stripping for request routing (whole-segment matching), root vs prefixed base paths, and auto-detected email base URLs including the prefix.

## Extending

- **Add a form template:** add `config/forms/<name>.json` and add `<name>` to `MetaController::FORMS` in `src/Controllers/MetaController.php`. Field types supported by the renderer include `text`, `email`, `password`, `number`, `color`, `tel`, `url`, `date`, `datetime-local`, `textarea`, `select`, `checkbox`, `checkbox-group` and `computed`. Sections whose fields are all hidden by `visibleIf` are hidden automatically (used by the asset form for type-specific sections).
- **Add a status, priority, category, channel, impact, urgency, resolution code, role or permission:** edit `config/itsm.json`. Workflow transitions live under `workflow`; SLA targets and matrix under `priorities` and `priorityMatrix`. If you add a workflow status, add it to `statuses` (and `activeStatuses` if it counts as open). Code reads these definitions dynamically.
- **Add or change a CI type, lifecycle status, criticality, environment or licence type:** edit `assetTypes`, `assetLifecycleStatuses`, `criticalities`, `environments` or `licenseTypes` in `config/itsm.json`. Type-specific form fields are declared in `config/forms/asset.json`, cleaned up in `AssetService::cleanAndValidate()` and validated/rendered dynamically from the metadata bundle.
- **Add a routing strategy:** add its definition to `routingStrategies` in `config/itsm.json`, then implement the assignment branch in `RoutingEngine::route()` (`src/Routing/RoutingEngine.php`). Rules store their own strategy. A rule with `strategy: "group_default"` resolves to the target group's `routingStrategy` (configured on the group form); any other rule strategy overrides the group default for that rule. Update the `least_load`/`round_robin`-style member selection and the groups' default options as needed.
- **Add or change a change type, risk, impact, category or status:** edit `changeTypes`, `changeRisks`, `changeImpacts`, `changeCategories` or `changeStatuses` in `config/itsm.json`. Statuses carry a `group` (`current`, `upcoming`, `past`) used by the overview; the workflow rules themselves are enforced in `ChangeService` (see `approve()`, `start()`, `complete()`, `cancel()`), so update those methods when adding new transitions.
- **Add an authentication provider (LDAP/AD, OIDC, SAML):** implement `TinyTickets\Auth\AuthProviderInterface` (`name()`, `credentialsFingerprint(Request)`, `authenticate(Request): ?UserDTO`). Return/provision a `secrets.json` `UserDTO` so roles, tenants, sessions and CSRF continue to work. Register the provider in `App::makeAuthManager()`; no controller or UI changes are needed. `LDAP` settings would be read in `config/config.php` and passed to the new provider.
- **Add an email trigger:** extend `NotificationService::queue()`/`compose()` in `src/Services/NotificationService.php` and update the templates in `src/Mail/templates/`.
- **Add a page:** add a module under `public/assets/js/pages/`, register the route in `app.js` with an optional permission guard, and add a navigation entry in `config/navigation.js`.

Known limitations:

- English-only interface and email templates.
- No attachment upload; tickets carry text fields and comments only.
- SLA clocks run on 24/7 calendar time; there are no business hours, holidays or per-tenant calendars.
- JSON files are suitable for small teams. Every mutation rewrites a whole document under a lock; there is no high-concurrency clustering, external database or cache.
- No automatic email retry worker, no automatic data retention purge, and no self-service password reset.
- Asset management is intentionally a basic CI register: CIs are not related to each other (no service dependency map or CI-to-CI relationships), there are no attachments or contract/cost fields, and decommission history is cleared on reactivation. CI types are limited to service, software and server unless extended in `config/itsm.json`.
- Change management is intentionally lightweight: one approving change manager (four-eyes) rather than a multi-member CAB workflow with voting/delegation; no change calendar UI or automatic blackout windows; collision checks consider shared affected CIs and planned windows (not staff availability, maintenance calendars or CI dependencies). Decommissioning an asset does not yet check for linked upcoming changes.
- Single-process PHP built-in server is for development; use Apache/Nginx with PHP-FPM for real deployments.

## Foreseeing problem management (next release)

Problem management is **not implemented yet**. The architecture and integration plan for the next release — problem records, known errors, root-cause analysis, workarounds, linking incidents and changes to problems, `problem_manager`/`problem_agent` roles, permissions, lifecycle, API endpoints, UI pages and how it plugs into the existing repository/service/transformer and event patterns — is documented in [`docs/problem-management-next-release.md`](docs/problem-management-next-release.md). The existing incident/change event style, CI ownership model and role union already provide the hooks that design relies on.

## Security notes

- **Local assets only.** All JavaScript, CSS, fonts and icons are bundled under `public/assets/vendor`. The Content-Security-Policy sent by `public/index.php` restricts scripts, connections, fonts and frames to the same origin (`style-src` also allows inline styles); there are no third-party requests. The app also sends `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy` and `Cache-Control: no-store` on API responses.
- **Sessions.** The session cookie is `HttpOnly`, `SameSite=Lax`, `Secure` when HTTPS is detected (including via `X-Forwarded-Proto`), uses strict mode and cookie-only sessions, and the session ID and CSRF token are regenerated at authentication. The session stores only user id, active tenant id, CSRF token and (for request-based providers) the provider name plus a non-secret credential fingerprint; the user is reloaded from `secrets.json` on every request so deactivation and role changes apply immediately.
- **CSRF.** Every `POST`, `PATCH`, `PUT` and `DELETE` request requires `X-CSRF-Token` matching the session token, checked with `hash_equals`. This applies to Basic-authenticated browser sessions too; a non-browser Basic API client must first obtain a session cookie and CSRF token from `/api/auth/session` or `/api/auth/context`.
- **Basic / Apache authentication.** HTTP Basic credentials are verified against the same `secrets.json` password hashes as the login form; there is no second password store. When Apache sends `REMOTE_USER`, the Basic password must still be forwarded and verified, and the Basic username must equal `REMOTE_USER`. Always use HTTPS; set `TINY_TICKETS_AUTH_BASIC=0` to disable Basic auth when it is not used. Logout cannot revoke browser-cached Basic credentials — that is controlled by the browser/Apache session.
- **Login throttling.** After 5 failed attempts within 15 minutes for the same IP + email pair, authentication is blocked for 15 minutes (`login_throttled`, HTTP 429). Both the login form and Basic auth provider share the throttle. Buckets are stored hashed in `data/rate_limits.json`; success clears the bucket.
- **Optimistic concurrency.** `PATCH /api/tickets/{id}` checks `version` when supplied and returns `409 version_conflict` if another update won.
- **Secrets.** `passwordHash` is never included in API responses by any transformer. Passwords are **hashed** with `password_hash()` (not encrypted). The `appSecret` is stored as plaintext in `secrets.json` and protected by file permissions (`0600`) and by keeping `data/` outside the web root. `secrets.json` and the rest of `data/` are never served by the web server.
- **Production basics.** Serve over HTTPS, set `TINY_TICKETS_URL` (including any subdirectory prefix) so email links use the correct public URL, keep `TINY_TICKETS_DEBUG=false`, point the web root (or alias) at `public/`, and make sure `data/` is writable only by the PHP process user. Note that link detection falls back to the `Host` header if `TINY_TICKETS_URL` is unset.

## License

Tiny Tickets is free software: you can redistribute it and/or modify it under the terms of the **GNU General Public License, version 3 only** (GPL-3.0-only), as published by the Free Software Foundation.

This program is distributed in the hope that it will be useful, but **without any warranty**; without even the implied warranty of merchantability or fitness for a particular purpose. See the `LICENSE` file for the full licence text, or <https://www.gnu.org/licenses/gpl-3.0.html>.

Copyright (C) 2026 Tiny Tickets contributors.
