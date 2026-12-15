# Tiny Tickets

Tiny Tickets is a small, self-hosted ITSM incident ticketing web application. It is built with PHP 8 (no Composer dependencies) and a vanilla ES-module browser UI (no build step) using locally bundled Bootstrap 5.3, Bootstrap Table, Bootstrap Icons and jQuery. All state lives in JSON files in a protected `data/` directory; there is no database server to run.

## Overview and features

- **Data-driven ITSM process.** Statuses, workflow transitions, priorities, the impact/urgency priority matrix, categories, channels, resolution codes, roles, permissions, SLA targets and routing strategies are defined in `config/itsm.json` and read by both backend and frontend.
- **Incident handling.** Report incidents, derive priority from a 3×3 impact/urgency matrix, mark major incidents (forced to `critical` / P1), assign to a support group and agent, work through an enforced workflow, add public replies or internal notes, resolve with a code and notes, close, reopen and cancel.
- **SLA clocks.** Response and resolution due dates are snapshotted from the priority policy. The first public staff reply (or resolving the incident) stops the response clock. `on_hold` pauses only the resolution clock; reopening a resolved or closed incident adds back the time spent waiting. Cancelled incidents never count as breached.
- **Routing rules.** Ordered, first-match-wins rules match on category, priority, channel and title/description keywords (`all` or `any`). A matched rule targets a support group using `group_default` (defer to the group's configured default), `round_robin`, `least_load` or `queue` (no auto-assignment). Missing or inactive target groups are skipped. A non-mutating routing preview is available in the admin UI.
- **Multi-tenancy.** One installation can host multiple tenants. Every query and mutation is scoped to the signed-in user's active tenant; only master administrators can create tenants or switch tenant context.
- **Users, roles and groups.** Users live in `data/secrets.json` with roles `master_admin`, `tenant_admin`, `manager`, `agent` and `requester`, plus support-group membership. Roles and permissions are defined in `config/itsm.json`.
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
- On Apache, set the document root to `public/`. `public/.htaccess` serves existing files directly and rewrites everything else to `public/index.php`. `public/router.php` does the equivalent for PHP's built-in server.
- `data/.htaccess` denies web access to the data directory as defence in depth for misconfigured hosts, but the primary protection is keeping `data/` out of the web root.

## Configuration

Runtime settings live in `config/config.php` and can be overridden with environment variables.

| Variable | Default | Purpose |
| --- | --- | --- |
| `TINY_TICKETS_DATA_DIR` | `<project>/data` | Directory for all JSON data, locks and logs. |
| `TINY_TICKETS_URL` | auto-detected | Public base URL used to build links in emails (for example `https://tickets.example.org`). |
| `TINY_TICKETS_DEBUG` | `false` | When true, HTTP 500 responses include exception class, message, file and line in `error.details`. |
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

If `TINY_TICKETS_URL` is empty, the base URL for email links is detected from the request (`Host` header and HTTPS / `X-Forwarded-Proto`). Set `TINY_TICKETS_URL` explicitly in production so email links are always correct.

## Architecture

```text
config/
  config.php            runtime configuration and environment variables
  itsm.json             data-driven ITSM definitions (statuses, matrix, roles, permissions, SLA)
  forms/*.json          data-driven form templates (tickets, assets, decommission, users, groups, routing, tenant, setup)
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
      pages/            one module per page (includes assets.js for the CI register)
      config/navigation.js  permission-filtered sidebar definition
    vendor/             locally bundled Bootstrap, Bootstrap Table, Bootstrap Icons, jQuery
src/                    PSR-4-style namespace TinyTickets (src/Autoload.php)
  App.php               composition root: wires repositories, services, controllers and routes
  Contracts/            repository and mail transport interfaces
  Data/Json/            JsonFileStore and JSON repositories
  Dto/                  typed data transfer objects
  Transformers/         output transformers and ticket input normalisation
  Services/             Auth, Setup, Ticket, Sla, Group, User, Tenant, RoutingRule,
                        Asset, Notification, Privacy, Meta, LoginThrottle
  Routing/RoutingEngine.php
  Mail/                 Mailer, MimeMessage and Log/Php/Smtp transports + templates
  Controllers/          thin HTTP controllers
  Core/                 Request, Response, Router, Session, HttpException
  Support/              Dates, Html, Ids, Input, ItsmConfig
tests/run.php           dependency-free test suite
data/                   runtime JSON documents, locks, mail log (not web-served)
```

**Backend layering**

1. **Contracts** (`src/Contracts`) define persistence and mail interfaces: `UserRepositoryInterface`, `TenantRepositoryInterface`, `GroupRepositoryInterface`, `AssetRepositoryInterface`, `TicketRepositoryInterface`, `RoutingRuleRepositoryInterface`, `OutboxRepositoryInterface`, `SequenceRepositoryInterface`, `MailTransportInterface`.
2. **Data/Json repositories** implement those interfaces over `JsonFileStore`. The store guards every file with a sibling `.lock` file (`flock` shared for reads, exclusive for mutations), writes to a temporary file and replaces the target atomically with `rename()`.
3. **DTOs** (`src/Dto`) carry typed aggregates between layers.
4. **Transformers** (`src/Transformers`) convert DTOs to API view models (output) and normalise raw create/update input (`TicketInputTransformer`, input). Presentation labels, SLA state, capability flags and visibility filtering are computed here.
5. **Services** (`src/Services`) hold business rules: workflow, SLA, routing (`Routing/RoutingEngine`), access scopes, setup, authentication, notifications and privacy. Mail transports live in `src/Mail`.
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
| `tickets.json` | Incident aggregates including requester details and email preference, classification, assignment, linked `assetIds`, SLA state, comments and timeline events. |
| `routing_rules.json` | Ordered routing rules with match mode, conditions, target group and assignment strategy. |
| `outbox.json` | Queued, sent and failed email records with recipient, subject, bodies, attempts, transport and error. |
| `counters.json` | Per-tenant ticket and configuration item counters (numbers look like `INC-000001` and `CI-000001`). |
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

| Permission | master_admin | tenant_admin | manager | agent | requester |
| --- | --- | --- | --- | --- | --- |
| Wildcard `*` | yes | | | | |
| `tickets.viewAll` | yes | yes | yes | | |
| `tickets.viewGroup` | yes | yes | yes | yes | |
| `tickets.create` | yes | yes | yes | yes | yes |
| `tickets.createOnBehalf` | yes | yes | yes | yes | |
| `tickets.update` | yes | yes | yes | yes | |
| `tickets.assign` | yes | yes | yes | yes | |
| `tickets.commentInternal` | yes | yes | yes | yes | |
| `admin.users` | yes | yes | | | |
| `admin.groups` | yes | yes | yes | | |
| `admin.routing` | yes | yes | yes | | |
| `admin.notifications` | yes | yes | yes | | |
| `admin.tenant` | yes | yes | | | |
| `admin.tenants` | yes | | | | |
| `assets.view` | yes | yes | yes | yes | |
| `assets.manage` | yes | yes | yes | | |

The master administrator has wildcard permission and is the only role that can create tenants, switch tenant context, or create/edit master administrators. The last active master administrator cannot be demoted or deactivated. Any authenticated user can add a public reply to an incident they can access; only staff roles with `tickets.commentInternal` can add internal notes.

Visibility scope:

- **`tickets.viewAll`** (master_admin, tenant_admin, manager): every incident in the active tenant.
- **Agent scope** (`tickets.viewGroup` or `tickets.update` without `viewAll`): incidents assigned to them, routed to one of their support groups, logged by them (`reportedById`, e.g. an agent reporting on behalf of a walk-in requester), or whose requester email matches their own.
- **Everyone else** (requesters): only incidents whose requester email matches their own login email.
- Comments and timeline events marked internal are stripped from responses for users without `tickets.commentInternal`.
- **Configuration items:** `assets.view` (all staff roles) can open the asset register and link CIs to incidents; `assets.manage` (master_admin, tenant_admin, manager) can register, edit, decommission and reactivate CIs. Requesters receive no asset inventory metadata or asset pages, but can see the CI summaries linked to their own incidents.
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

Successful creates return `201`. Common error codes include `setup_required` (428), `validation_failed` (422), `invalid_credentials` / `unauthorized` (401), `forbidden` (403), `csrf_failed` (403), `login_throttled` (429), `version_conflict` (409), `already_sent` (409), `ticket_cancelled` (409), `asset_in_use` / `asset_decommissioned` / `already_decommissioned` / `asset_not_decommissioned` (409), `ticket_not_found` / `asset_not_found` (404) and `server_error` (500).

## Testing

```sh
php tests/run.php
```

The suite is dependency-free and runs against a temporary data directory, so it never modifies `data/`. It currently contains 49 tests covering:

- Setup validation, first-run initialisation, `secrets.json` hashing/permissions, setup lock-out.
- Users, roles, master-admin safeguards, password policy, duplicate email rejection, `passwordHash` omission from API output.
- Support groups, routing rule validation/order, routing preview (no cursor mutation), round-robin, least-load (via `group_default`) and queue routing, and major-incident P1.
- Ticket creation, derived priority and SLA targets, workflow enforcement, requester/agent/manager visibility scopes (including agents retaining access to incidents they reported), filtering, search and pagination.
- Internal notes vs public replies, email content privacy (no internal or resolution notes), on-hold pause, priority changes while on hold (no double-counted pause), reopen extension, requester reply auto-reopen, SLA recalculation, version conflicts.
- Unsubscribe suppression and timeline visibility.
- Multi-tenant isolation and tenant context switching, dashboard scoping, outbox masking and retry rules, input helper normalisation.
- Asset management: CI numbering, service/software/server fields, validation (asset tag uniqueness, IP, dates, licence counts, forbidden direct `decommissioned` status), type-change field cleanup, incident linking/filtering and requester restrictions, staff-only CI audit events, decommission blocking with open incidents, required reason, read-only decommissioned state, historical links, reactivation, asset permissions and tenant isolation.

## Extending

- **Add a form template:** add `config/forms/<name>.json` and add `<name>` to `MetaController::FORMS` in `src/Controllers/MetaController.php`. Field types supported by the renderer include `text`, `email`, `password`, `number`, `color`, `tel`, `url`, `date`, `textarea`, `select`, `checkbox`, `checkbox-group` and `computed`. Sections whose fields are all hidden by `visibleIf` are hidden automatically (used by the asset form for type-specific sections).
- **Add a status, priority, category, channel, impact, urgency, resolution code, role or permission:** edit `config/itsm.json`. Workflow transitions live under `workflow`; SLA targets and matrix under `priorities` and `priorityMatrix`. If you add a workflow status, add it to `statuses` (and `activeStatuses` if it counts as open). Code reads these definitions dynamically.
- **Add or change a CI type, lifecycle status, criticality, environment or licence type:** edit `assetTypes`, `assetLifecycleStatuses`, `criticalities`, `environments` or `licenseTypes` in `config/itsm.json`. Type-specific form fields are declared in `config/forms/asset.json`, cleaned up in `AssetService::cleanAndValidate()` and validated/rendered dynamically from the metadata bundle.
- **Add a routing strategy:** add its definition to `routingStrategies` in `config/itsm.json`, then implement the assignment branch in `RoutingEngine::route()` (`src/Routing/RoutingEngine.php`). Rules store their own strategy. A rule with `strategy: "group_default"` resolves to the target group's `routingStrategy` (configured on the group form); any other rule strategy overrides the group default for that rule. Update the `least_load`/`round_robin`-style member selection and the groups' default options as needed.
- **Add an email trigger:** extend `NotificationService::queue()`/`compose()` in `src/Services/NotificationService.php` and update the templates in `src/Mail/templates/`.
- **Add a page:** add a module under `public/assets/js/pages/`, register the route in `app.js` with an optional permission guard, and add a navigation entry in `config/navigation.js`.

Known limitations:

- English-only interface and email templates.
- No attachment upload; tickets carry text fields and comments only.
- SLA clocks run on 24/7 calendar time; there are no business hours, holidays or per-tenant calendars.
- JSON files are suitable for small teams. Every mutation rewrites a whole document under a lock; there is no high-concurrency clustering, external database or cache.
- No automatic email retry worker, no automatic data retention purge, and no self-service password reset.
- Asset management is intentionally a basic CI register: CIs are not related to each other (no service dependency map or CI-to-CI relationships), there are no attachments or contract/cost fields, and decommission history is cleared on reactivation. CI types are limited to service, software and server unless extended in `config/itsm.json`.
- Single-process PHP built-in server is for development; use Apache/Nginx with PHP-FPM for real deployments.

## Security notes

- **Local assets only.** All JavaScript, CSS, fonts and icons are bundled under `public/assets/vendor`. The Content-Security-Policy sent by `public/index.php` restricts scripts, connections, fonts and frames to the same origin (`style-src` also allows inline styles); there are no third-party requests. The app also sends `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy` and `Cache-Control: no-store` on API responses.
- **Sessions.** The session cookie is `HttpOnly`, `SameSite=Lax`, `Secure` when HTTPS is detected (including via `X-Forwarded-Proto`), uses strict mode and cookie-only sessions, and the session ID and CSRF token are regenerated at sign-in. The session stores only user id, active tenant id and CSRF token; the user is reloaded from `secrets.json` on every request so deactivation and role changes apply immediately.
- **CSRF.** Every `POST`, `PATCH`, `PUT` and `DELETE` request requires `X-CSRF-Token` matching the session token, checked with `hash_equals`.
- **Login throttling.** After 5 failed attempts within 15 minutes for the same IP + email pair, sign-in is blocked for 15 minutes (`login_throttled`, HTTP 429). Buckets are stored hashed in `data/rate_limits.json`; success clears the bucket.
- **Optimistic concurrency.** `PATCH /api/tickets/{id}` checks `version` when supplied and returns `409 version_conflict` if another update won.
- **Secrets.** `passwordHash` is never included in API responses by any transformer. Passwords are **hashed** with `password_hash()` (not encrypted). The `appSecret` is stored as plaintext in `secrets.json` and protected by file permissions (`0600`) and by keeping `data/` outside the web root. `secrets.json` and the rest of `data/` are never served by the web server.
- **Production basics.** Serve over HTTPS, set `TINY_TICKETS_URL` so email links use the correct public URL, keep `TINY_TICKETS_DEBUG=false`, leave the web root pointed at `public/`, and make sure `data/` is writable only by the PHP process user. Note that link detection falls back to the `Host` header if `TINY_TICKETS_URL` is unset.

## License

Tiny Tickets is free software: you can redistribute it and/or modify it under the terms of the **GNU General Public License, version 3 only** (GPL-3.0-only), as published by the Free Software Foundation.

This program is distributed in the hope that it will be useful, but **without any warranty**; without even the implied warranty of merchantability or fitness for a particular purpose. See the `LICENSE` file for the full licence text, or <https://www.gnu.org/licenses/gpl-3.0.html>.

Copyright (C) 2026 Tiny Tickets contributors.
