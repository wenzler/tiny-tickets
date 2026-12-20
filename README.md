# Tiny Tickets

Tiny Tickets is a small, self-hosted ITSM incident ticketing web application. It is built with PHP 8 (no Composer dependencies) and a vanilla ES-module browser UI (no build step) using locally bundled Bootstrap 5.3, Bootstrap Table, Bootstrap Icons and jQuery. State lives in JSON files in a protected `data/` directory by default (dependency-free), with an optional SQLite/PDO relational backend selected by configuration; no database server is required either way.

## Overview and features

- **Data-driven ITSM process.** Statuses, workflow transitions, priorities, the impact/urgency priority matrix, categories, channels, resolution codes, roles, permissions, SLA targets and routing strategies are defined in per-domain fragments in `config/itsm/*.json` and read by both backend and frontend.
- **Incident handling.** Report incidents, derive priority from a 3×3 impact/urgency matrix, mark major incidents (forced to `critical` / P1), assign to a support group and agent, work through an enforced workflow, add public replies or internal notes, resolve with a code and notes, close, reopen and cancel.
- **Unified SLA/SLM clocks and business calendars.** Incidents snapshot response/resolution targets with contract → service/CI matrix → priority-precedence, service requests carry response/fulfilment clocks and changes carry implementation clocks from the tenant SLA policy. Due dates are calculated through configurable business calendars (`#/sla`, `/api/sla-calendars`): weekly working intervals in an IANA timezone, holidays and assignments to contracts/CIs/support groups with a default/24/7 fallback. Pause statuses (including `on_hold` and configurable statuses), pause history/audit events, reopen/priority recalculation, effective policy/calendar source, idempotent near-breach/breach alerts via `php bin/sla-check` and outbox pointers, and unified reporting metrics are supported. Tenants without calendars keep the legacy 24/7 behaviour.
- **Routing rules.** Ordered, first-match-wins rules match on category, priority, channel and title/description keywords (`all` or `any`). A matched rule targets a support group using `group_default` (defer to the group's configured default), `round_robin`, `least_load` or `queue` (no auto-assignment). Missing or inactive target groups are skipped. A non-mutating routing preview is available in the admin UI.
- **Multi-tenancy.** One installation can host multiple tenants. Every query and mutation is scoped to the signed-in user's active tenant; only master administrators can create tenants or switch tenant context.
- **Users, roles and scoped assignments.** Users are tenant-bound and can hold multiple **scoped role assignments** (`{role, scopeType, scopeId}` with scope `tenant`, `queue` (support group) or `ci`) using BMC Helix-style role names — `core:master_administrator`, `core:tenant_administrator`, `app:tiny_tickets:incident_manager`, `app:tiny_tickets:incident_coordinator`, `app:tiny_tickets:change_manager`, `app:tiny_tickets:change_coordinator`, `app:tiny_tickets:configuration_manager`, `core:message_gateway`, `app:tiny_tickets:ci_discovery`, `app:tiny_tickets:service_requester`. Effective permissions are additive and enforced with object-level scope checks on API lists and actions. Legacy role keys are canonicalised on input. See [`docs/roles-and-directory.md`](docs/roles-and-directory.md).
- **Local accounts, per-tenant LDAP/AD and identity providers.** The setup wizard chooses **Local accounts** or **LDAP / Active Directory** for the first tenant. Identity lookup/authentication is abstracted behind `UserDirectoryProviderInterface` with `LocalUserDirectoryProvider`, `LdapUserDirectoryProvider` and `UserDirectoryManager`. Each tenant uses one namespace: all tenant users (including tenant administrators and service accounts) come from local accounts or LDAP according to the tenant mode. `core:master_administrator` accounts exist globally **above tenants** (`tenantId: null`) and are never part of a tenant user list or group; they remain local installation-level break-glass accounts. Directory connections are stored per tenant (bind password encrypted with AES-256-GCM); master administrators can configure any tenant, and tenant administrators with `core:admin.auth` can configure/test their own tenant's connection and switch between local and LDAP sign-in (local switching converts one tenant administrator to a local password account first). LDAP/AD users are provisioned with an external DN and authenticate by directory simple bind (LDAPS/StartTLS via a dependency-free PHP LDAP client). Master administrators create tenants and appoint `core:tenant_administrator`s; tenant administrators manage tenant data and (in LDAP tenants) provision non-admin directory users.
- **Authentication providers (Basic, Apache Basic), service accounts and API tokens.** HTTP Basic (`Authorization: Basic …`) and Apache Basic Auth (`REMOTE_USER` + forwarded Basic password with `CGIPassAuth On`) verify against the user's identity provider via `CredentialVerifier` (local password hash or LDAP bind). `AuthProviderInterface`/`AuthManager` remain pluggable. Accounts have `accountType: person|service` and an `apiOnly` hard switch: service accounts (and any API-key-only account) have no interactive login and authenticate only with hashed per-user API tokens (`Authorization: Bearer tt_…`), restricted by token type (`full`, `mail_gateway`, `sale_sail_inbound`, `sale_sail_mail_gateway`, `ci_register`, `ci_register_update`). Bearer requests bypass CSRF because they are not ambient cookies.
- **Platform shell, namespaced roles and Administration.** `config/plugins.json` declares every app identically and all apps use the same toggleable enablement, module metadata and API-prefix gating (`plugin_disabled`). Roles and permissions are namespaced (`core:*` for kernel roles, `app:<appId>:*` for app roles/permissions). Only `core:master_administrator` (Installation scope + tenant switching) and `core:tenant_administrator` (own tenant) access **Administration** at `/admin/overview`; the rail gear opens `/admin/overview` and the first-run wizard remains `/setup`. Administration groups Installation (master tenants/overview), Tenant administration (users, workspace settings, authentication, apps), and Messaging (mail accounts & delivery agents, outbox & email log, notification bindings, plus app-contributed sections such as Sale Sail mail); app manifests contribute `adminSections` that are blended into the Administration sidebar/overview when enabled and permitted. Personal main-app preference lives in the user menu. The sign-in page is neutral: it shows `<organisation> - ITSM` with short summaries of the modules enabled for the primary tenant (from the public session `loginContext`), without `tt-brand` chrome or product marketing; `tt-brand` identity is reserved for authenticated shells. Tiny Tickets has no Administration section; its workspace sidebar is grouped into Service desk, Service management (Services, Configuration items, DCIM), Data (Customers & contracts, Data management with Categories/Option lists/SLA levels/Service catalogue and approval queue, Teams & groups, Routing rules, Support queues), Reports (Service reports with service selector, Operations, Improvement; restricted to manager roles via `app:tiny_tickets:reports.view`) and Trust. All data-management changes (categories, lists, SLA levels, service catalogue items, customers/contracts, routing rules, support queues, teams/groups) follow a maker-checker workflow: data administrators submit, Data Manager (`app:tiny_tickets:data_manager`) approves/rejects, approved changes apply automatically. Services has a New service button; My CIs is a filter. Demo accounts include demo-admin@northwind.example, demo-tenant-admin@northwind.example, demo-user@northwind.example, demo-agent@northwind.example, demo-service-owner@northwind.example, demo-project-owner@northwind.example, demo-drawer-owner@northwind.example, demo-data-admin@northwind.example and demo-data-manager@northwind.example (password demo; legacy bare usernames such as demo-user are also accepted on sign-in and upgraded to their domain address). See [`docs/platform-shell.md`](docs/platform-shell.md).
- **Shared tasks, checklists and approval chains.** Tenant-scoped tasks with checklists, assignees, groups, due dates and audited completion, plus declarative approval chains (`single`, `all`, `any`, `ordered`) with reject reasons, delegation, expiry and self-approval prevention. Attachable to incidents, changes, problems, service requests and PIRs through a shared Tasks & approvals panel; permissions in `config/itsm/permissions.json`; included in tenant export/clone/delete. See [`docs/tasks-and-approvals.md`](docs/tasks-and-approvals.md).
- **Storage backends.** JSON generation-2 remains the default. `TINY_TICKETS_STORAGE=sqlite` (with `pdo_sqlite`) selects a PDO SQLite relational backend with dedicated tables/indexes, schema migrations, transactions, WAL concurrency, atomic sequences/outbox leases, read-only mode and an offline `bin/migrate-storage` tool (dry-run, count/checksum verification, unsafe-overwrite refusal). See [`docs/storage.md`](docs/storage.md).
- **ITIL change management.** Change requests with type, risk, impact, category, schedule window, affected CIs, implementation/rollback/test plans and an audit timeline. Workflow: draft → submitted → approved/rejected (four-eyes approval by a `app:tiny_tickets:change_manager`, creators cannot approve/reject their own changes) → in_progress → completed/failed; draft/submitted/approved can be cancelled. **Collision handling** blocks approval and start of overlapping or concurrent changes on shared CIs. The overview groups changes into **Current / Upcoming / Past**. Change roles (`app:tiny_tickets:change_coordinator`, `app:tiny_tickets:change_manager`), within assignment scope, see full change detail; CI owners get detailed CI data in **My CIs** and basic information about approved/past changes affecting only their own CIs.
- **Change templates and freeze / maintenance calendar.** Tenant change templates (`config/forms/change_template.json`, `#/change-templates`) prefill classification, plans and an optional weekly UTC schedule; repeatable low-risk standard changes can be marked pre-approved, create directly as approved with a `change_preapproved` audit event, and snapshot the template name/version on each change. Change calendar (`#/change-calendar`) shows monthly changes plus freeze/blackout and maintenance windows; global or CI-specific freezes appear as `freezeConflicts` and block submission, approval and start with `409 change_freeze`. See [`docs/change-templates-and-calendar.md`](docs/change-templates-and-calendar.md).
- **Post-closure feedback, PIR and continual improvement.** Resolved/closed incidents create a tokenised 30-day CSAT invitation emailed with the closure notification (`#/feedback` public page; average/satisfaction metrics in `#/improvement`). Major incidents automatically get a draft post-incident review (PIR) on resolution/closure; any resolved/closed incident can be reviewed. Owned improvement actions track source, owner, due date, priority and overdue state in one register. See [`docs/continual-improvement.md`](docs/continual-improvement.md).
- **Tenant export, import and clone.** Master administrators and tenant administrators (own tenant) export integrity-checked JSON bundles (`blueprint` configuration or `full` with transactions and attachments) without password hashes, API tokens or LDAP secrets. Master administrators can merge-import into an existing tenant (dry-run preview, natural-key matching, reference remapping) or clone into a new tenant with automatic rollback on failure. See [`docs/tenant-transfer.md`](docs/tenant-transfer.md).
- **Release and deployment management.** Approved changes can be grouped into planned releases (`releases.json`, `REL-…` references) with UTC deployment windows, owner/support group, optional maintenance-window links and go/no-go checklists. Readiness and deployment gates enforce approved changes and complete checks and return clear `409` codes for freeze conflicts (`release_freeze`), unapproved changes (`release_changes_not_approved`) and collisions (`release_collision`); starting a release starts its linked changes through the change workflow. Deploying records outcome (`deployed` / `rolled_back` / `failed`), verification result, rollback reason, notes, linked incidents and audit events, then auto-completes or fails in-progress linked changes. The change calendar shows release markers/windows with linked change counts and conflict warnings; `#/releases` and `#/releases/{id}` provide list/create/edit/detail screens. Failed/rolled-back releases link to PIRs (`releaseId`/`changeId`) and improvement actions (`release_failure` source). Reporting adds release success/failure/rollback/on-time/lead-time metrics. Releases transfer/clone with remapped references and cascade-delete with tenants. See [`docs/release-management.md`](docs/release-management.md).
- **Tenant-configurable service catalogue.** `service_catalog_items.json` and `ServiceCatalogService` provide catalogue CRUD (through data approval), per-item request form schemas validated server-side, eligibility rules (roles/groups/organisations/contracts/locations/CIs with all/any precedence), visibility (`public`/`internal`/`hidden`), approval policy metadata, cost/chargeback fields, token or currency pricing lines with one-time/monthly cadence and per-seat flags, billing model (`one_time`/`subscription`), product keys, quantity fields, removal request mappings, fulfilment hook declarations, fulfilment checklist, linked change template/knowledge references and item versions. Dynamic forms support `ci-select` and `ci-multiselect` fields backed by restricted CMDB references. Catalogue items are assigned to data-managed `service_catalog_categories` (label, icon, colour, order and active flag) and owners with `app:tiny_tickets:service_catalog.manageOwn` can maintain only their own offerings through data approval. `GET /api/service-catalog` returns only eligible active visible items; service request creation validates item fields, rejects ineligible items, snapshots name/version/formData/cost/pricing/quantity/approval policy/product metadata and keeps legacy `catalogItem` requests compatible. Data management has a Service catalogue tab with JSON form/eligibility/pricing/hooks editors; New service request renders the selected item's dynamic FormRenderer form. Catalogue items round-trip through tenant export/import/clone and are purged on tenant deletion. See [`docs/service-catalogue.md`](docs/service-catalogue.md).
- **Work Plaza self-service portal and approval inbox (plugin app).** Built-in manifest app `work_plaza` (`#/plaza`, `/api/plaza`) provides a toggleable self-service plaza. It opens on a **category-first landing page** driven by data-managed catalogue categories (no all-offerings preload): selecting a category or running a search fetches eligible offerings server-side with filtering and pagination, then renders per-item request forms. Dynamic request forms support `ci-select`/`ci-multiselect` fields backed by the narrow `cmdb:reference` portal-safe CI projection (minimal id/ciNumber/name/type/label, active CIs only, server-side validation and snapshot). Offerings can be one-time or subscriptions with token/currency pricing lines (one-time or monthly, optional per seat); fulfilled subscription requests run declarative fulfilment hooks and create Work Plaza-owned product inventory lines in `work_plaza_products.json` under **My products**, with quantity/pricing snapshots, normal removal requests through the configured removal offering, idempotent ghost tolerance and product-manager reconciliation. Strictly own-scoped My requests and My incidents show safe status/expected dates/public reply timelines and follow-up messages; the manager approval inbox uses the shared approval primitive (approve/reject with reason/delegate; rejection requires a reason; decisions update request status/audit event and queue a `service_request_decided` outbox email); own closure feedback links and published end-user Help articles complete the portal. Work Plaza is an API consumer (`WorkPlazaService` depends only on `WorkPlazaApiClientInterface` plus its own inventory service; the local adapter calls Tiny Tickets' portal API boundary, with an HTTP adapter swappable for standalone deployment). Dedicated `app:work_plaza:offering_owner` (own catalogue offerings) and `app:work_plaza:product_manager` (tenant product inventory corrections) roles separate portal responsibilities from Tiny Tickets approvals/fulfilment/data governance. Portal projections exclude internal notes, resolution/fulfilment internals, staff-only CI/change details and other users'/tenants' records; the app is gated by tenant plugin enablement and owns its backend module/API prefix/frontend module. Demo seeder enables Work Plaza with pending approval and subscription/product fixtures. See [`docs/work-plaza.md`](docs/work-plaza.md).
- **Sale Sail built-in sales CRM app (plugin app).** Manifest app `sale_sail` (`#/sale-sail`, `/api/sale-sail`) provides isolated pre-contract prospect companies/contacts, leads, opportunities, activities, an eight-step preparation checklist with editable field hints, a focused **Cold calling** workbench (`#/sale-sail/cold-calling`) with fast top search, CTI `tel:` links, one-at-a-time navigation, owner-scoped callbacks/wait state and CSV/JSON/vCard import. Campaigns own product context, call scripts, materials and info-package templates; leads carry campaign/company-profile/contact/script-override/referrer context; the activity log and next-action scheduling stay primary; Tiny Tickets customer conversion remains optional/gracefully disabled when the Tiny Tickets app is disabled in Apps & plugins. Priced offers (`SaleSailOfferDTO`, `sale_sail_offers.json`) record monetary value, currency, status (`draft`/`prepared`/`sent`/`accepted`/`declined`/`superseded`) and notes on leads/opportunities, with the full offer history shown on both workspaces. Plain-text CRM mail threads are linked to leads and a `#/sale-sail/mail` mailbox: Web sends queue `text/plain` messages through the framework’s central mail accounts (`bin/mail-agent` with `mailProfile: "sale_sail"`, dedicated `sale_sail_mail_gateway` token) with protected `sale_sail_mail_message` attachments; inbound mail is normalised from HTML to text (`HtmlToText`/MIME parser), matched by stored thread refs → lead email → contact email → known prospect domain (excluding free-mail/own domains) → explicit allowed domain, and unknown senders follow the configured `create_lead`/`ignore` policy. Sale Sail contributes its own `adminSections` **Messaging → Sale Sail mail** setup page and overview card under `/admin`; the shared Administration sidebar/overview dynamically blend enabled app contributions (including Tiny Tickets Notification bindings) with permission filtering. Roles `app:sale_sail:sales_rep` (`view`/`manage`/`mail.use`) and `app:sale_sail:sales_manager` (adds `mail.manage`, `transfer`, `reports.view`) separate pipeline/mail work from customer conversion, with `app:sale_sail:inbound_agent` and `app:sale_sail:mail_agent` service principals. Cross-app grants request Tiny Tickets `customers:read/write` and `contracts:read/write`; `TinyTicketsCustomerApi` enforces grant + actor permissions and Sale Sail returns `tiny_tickets_disabled`/`available:false` when Tiny Tickets is disabled. Forms/config are data-driven; records transfer/clone with remapped ids and purge on tenant deletion; demo seeds Sale Sail mail and sales accounts. See [`docs/sale-sail.md`](docs/sale-sail.md).
- **Cross-app capability grants, delegated app tokens and provider HTTP API.** Tenant-scoped app grants (`app_grants.json`, `AppGrantService`) enforce manifest `requestedGrants` ∩ provider `exposedScopes` at the owning API boundary via `403 app_grant_missing`, in addition to the acting user's own permissions/ownership scope. Built-in manifests provide backward-compatible defaults until customised; tenant/master administrators manage per-provider scopes with checkboxes in **Administration → Apps & plugins** (`PATCH /api/platform/apps/{id}/grants`), including explicit full revocation, updated actor/time and a bounded grant/app-access audit log (`app_grant_audit.json`) shown in the UI. Authenticated users can exchange identity via `POST /api/platform/app-tokens/exchange` for short-lived HMAC-signed delegated app tokens (`ttapp_…`, caller/provider audience, tenant, actor, scope subset, expiry); Tiny Tickets exposes the portal-safe provider API at `/api/tiny-tickets/v1/portal/...` guarded by those tokens, grants, plugin enablement and actor permissions, while `HttpWorkPlazaApiClient` + `StreamHttpTransport` let a standalone Work Plaza consume it over HTTP without changing its facade/frontend. Tenant administrators can create per-app service-principal client credentials (`app_credentials.json`) bound to an API-only service account and granted-scope subset, exchange `clientId`/`clientSecret` (JSON or HTTP Basic) at `POST /api/platform/app-tokens/client-credentials` for short-lived `ttapp_…` tokens, and rotate or revoke them from **Administration → Apps & plugins**; rotation/revocation immediately invalidates outstanding tokens, secrets are shown once and hashed at rest, and credential/token actions are audited. Explicit grants transfer with tenant bundles and are purged on deletion (app credentials are not exported; recreate them after import/clone); app grants are separate from human roles. See [`docs/platform-shell.md`](docs/platform-shell.md).
- **Queue-bound service requests and Support Agent role.** Every catalogue item must nominate an owning support queue; legacy requests default to the tenant's Service Desk queue. Requesters (`app:tiny_tickets:service_requester`) see and act on only their own requests and no longer get KCS workspace or change-overview permissions. `app:tiny_tickets:support_agent` is the frontline engineer role (queue/assigned incidents and service-request fulfilment, internal/public updates, tasks/approvals, no tenant-wide view or reports); `service_request_coordinator` is queue-scoped via `service_requests.viewGroup`; managers keep tenant-wide visibility and approval. Starting a request auto-assigns the queue agent and explicit assignees must belong to the owning queue; lists expose queue/assignee columns and support-queue filters. Demo account `demo-agent@northwind.example` exercises the queue agent flow.
- **Major incident command, communications and PIR linkage.** Incidents keep the `majorIncident` P1 flag and add declaration metadata, incident commander/comms lead/scribe roles, stakeholder summary, major status, next-update due, structured `public`/`stakeholder`/`internal` updates with channels and an audit timeline, child/duplicate incident links, related problems/known errors changes/freeze context/CIs, and PIR linkage. `app:tiny_tickets:major_incidents.manage` gates command changes; assigned command roles can post updates; requesters only see customer-safe updates, and internal updates never enter requester email/outbox messages. Incident detail embeds the command panel with FormRegistry forms; the dashboard lists open major incidents. Structured updates are exported/cloned/remapped and purged with tenant data. See [`docs/major-incidents.md`](docs/major-incidents.md).
- **Durable background jobs and leased CLI worker.** `JobService`, `JobRepositoryInterface` (`jobs.json` on JSON, indexed `jobs` table with migration 5 on SQLite) and `bin/job-worker` provide tenant-scoped/global durable jobs with payload secret redaction, atomic leases/expiry reclaim across workers, idempotency keys, bounded batches, exponential retry/backoff, dead-lettering, result/error inspection and ID-based filters. Built-in idempotent handlers wrap SLA alert sweeps (`sla_check`) and archival (`archive_records`), with a pluggable handler registry for future retention/exports/webhooks. A PostgreSQL `PostgresJobRepository` and `config/sql/postgres_jobs.sql` DDL are included ready for the #18 PostgreSQL storage adapter (transactional `FOR UPDATE SKIP LOCKED` claims and idempotency conflict handling). HTTP writes only enqueue; cron/systemd runs `--once` or long-lived worker with graceful SIGTERM/SIGINT handling. Tenant deletion purges tenant jobs while global jobs survive; runtime jobs are excluded from tenant exports. See [`docs/jobs.md`](docs/jobs.md).
- **Reporting read models and bounded KPI reports.** `ReportingQueryService` applies explicit tenant-timezone date ranges, filters (service, support group, priority, category, customer organisation, contract), row limits and truncation metadata; SQLite storage pushes date/filter/limit predicates into tenant table queries while JSON mode applies identical bounded semantics with documented row limits. `ReportingService::kpiReport` delivers standard incident (MTTA/MTTR, SLA attainment/breach %, near-breach, paused time, SLA compliance, reopen rate, aged backlog, CSAT), service request (response/fulfilment breach and near-breach metrics), change (success/failure, rollback, implementation SLA breach/near-breach, paused time, emergency %, lead time, on-time), problem, knowledge, improvement and customer/contract KPIs with report definitions from `config/itsm/reports.json`; `GET /api/reports/kpis`, `/api/reports/kpis/export` and `/api/reports/definitions` are manager-role restricted (`reports.view`) with safe CSV export headers/escaping. The Reports workspace includes a KPI report page with date/timezone/service/group/priority/category filters and CSV download. `ReportingReadModelService` and `bin/reporting-read-model --tenant=<slug> [--rebuild|--verify]` rebuild/verify offline per-tenant KPI snapshots. See [`docs/reporting.md`](docs/reporting.md).
- **Mail accounts, outbox and message gateway agents.** Core renders notifications into the outbox against central **mail accounts** (sender/mailbox identities with default/outbound/inbound capability) and never talks SMTP/IMAP. Setup owns mail accounts/delivery agents/outbox; each app binds accounts to its own use cases (Tiny Tickets has a default notification account and optional per-support-queue account/inbound bindings). A separate CLI `bin/mail-agent` with an API token, SMTP/IMAP credentials, SASL/TLS and optional filter plugins leases matching outbox messages (Tiny Tickets notifications or Sale Sail plain-text CRM mail via `mailProfile: "sale_sail"`), retries transient failures, reports sent/failed states and checks IMAP only for DSN/bounce messages. The **not-recommended inbound skeleton** only appends requester replies to known notification threads; it does not create tickets or deliver mail into support queues. See [`docs/mail-agent.md`](docs/mail-agent.md).
- **GDPR-conscious email.** All outbound mail is no-reply and points generically to the incident. Customer email is sent only to the requester for notifications/status changes and for staff public replies **explicitly marked as via email**; internal notes, resolution notes and sensitive details are never emailed. Customers also receive staff new-incident/update notifications (generic pointers, never note bodies). Every customer mail carries an unsubscribe link and a link to the privacy page.
- **CI discovery / autoregistration CLI.** `bin/ci-discovery` accepts IP ranges, location, owner, tenant hints and CI defaults, runs a plugin (example `plugins/nmap_discover.py` using nmap OS/service fingerprinting) or reads JSON/stdin for host self-registration (Puppet/post-install), and submits full CI JSON definitions with a least-privilege API token (`ci_register` for new only, `ci_register_update` for register/update). See [`docs/ci-discovery.md`](docs/ci-discovery.md).
- **Basic asset management (CMDB).** Configuration items (CIs) for **services**, **software** and **servers** with common ITIL attributes (CI number, name, type, lifecycle status, criticality, environment, owner, support group, location, go-live/end-of-support/review dates, notes) and a few type-specific fields (service hours/availability; vendor/version/licence details; hostname/IP/OS/model/serial/asset tag). Incidents can be linked to one or more CIs from the incident form, and CIs can be **decommissioned** with a recorded reason and timestamp (blocked while open incidents remain linked, historical links kept, reversible by reactivation).
- **Saved cross-entity Views.** Tenant users create shared/private search profiles combining incidents, changes, problems, service requests, knowledge and CIs with per-section status presets, keywords, support-group filters and ownership flags. Views support a shared tenant default and per-user personal default (`#/views`, `/api/views`). See [`docs/views.md`](docs/views.md).
- **Vulnerability management (generic objects + NIST example provider).** Core stores provider-neutral vulnerability definitions with affected product/version ranges, matches them live against CI properties (OS, vendor, model, version, database engine) and surfaces findings on the service-owner report (owned CIs + dependency closure) and `/api/vulnerabilities`. External integrations own fetching/scheduling and post generic objects or NIST NVD payloads (`nist_nvd` provider adapter); the dedicated `app:tiny_tickets:security_manager` role grants vulnerability API access without full CMDB write access. See [`docs/vulnerabilities.md`](docs/vulnerabilities.md).
- **Customer organisations, contacts, sites and contracts.** Tenants can manage client organisations, contacts (optionally linked to tenant users), sites and contracts/entitlements (`#/customers`, `config/forms/customer_*.json`). Tickets, service requests, CIs, changes and problems can reference customers/contracts; active contracts covering the organisation/CIs are auto-selected and can override incident response/resolution SLA targets. Contract **Support hours**, **Availability target** and site **Service hours** are data-managed selects validated against the tenant option lists (`service_hours`, `availability_targets` in Data management), not free text. Directory users lazily create/link LDAP-scoped customer organisations and contacts. See [`docs/customers.md`](docs/customers.md).
- **LDAP/AD tree-scope directory population and AD group → role mappings.** The directory tree scope (`baseDn` + `userFilter`) defines the exact company userbase without bulk-importing everyone: users are provisioned just-in-time on login or agent action (requester selection/incident/service-request logging) as tenant users and customer contacts. Tenants map AD/LDAP group memberships (DN or CN/name) to non-privileged tenant roles; mapped roles reconcile on login while manual assignments are preserved. Tenant administrators can manage their own tenant's mappings; master administrators or tenant administrators with `core:admin.auth` manage the directory connection and backend. See [`docs/customers.md`](docs/customers.md) and [`docs/roles-and-directory.md`](docs/roles-and-directory.md).
- **ITIL problems, service requests and knowledge (KCS).** Problem lifecycle with known errors/workarounds/root causes and links to incidents/changes/CIs; service request catalogue with approvals and fulfilment; KCS knowledge articles with draft/review/published/archived lifecycle, explicit `internal` (default, agents only) or `end_user` audience and service coverage. Only published `end_user` articles appear in Work Plaza Help; staff show audience badges and an audience filter. Roles: `app:tiny_tickets:problem_manager`, `app:tiny_tickets:problem_coordinator`, `app:tiny_tickets:problem_user`, `app:tiny_tickets:support_agent`, `app:tiny_tickets:service_request_manager`, `app:tiny_tickets:service_request_coordinator`, `app:tiny_tickets:service_requester`, `app:tiny_tickets:knowledge_manager`, `app:tiny_tickets:knowledge_coordinator`, `app:tiny_tickets:knowledge_user`, `app:tiny_tickets:data_admin`, `app:tiny_tickets:data_manager`. Service requests are bound to an owning support queue (catalogue item queue or default Service Desk); requesters see only their own submissions and have no KCS workspace, support agents (`support_agent`) handle queue/assigned incidents and requests, request coordinators are queue-scoped, and only managers have tenant-wide service-request visibility.
- **Service operations dashboard.** `#/operations` + `GET /api/operations/dashboard` give operations managers, team leads and service managers a cross-service reliability view: open/major/SLA-breached/unassigned incidents, current-year SLO compliance, top risks, CSAT/vulnerability summary, support-group/assignee workload, priority incidents, service health and active change pipeline for visible services. See [`docs/operations-dashboard.md`](docs/operations-dashboard.md).
- **Service profile workspace.** `#/services` and `#/services/{id}` compose a service-centric governance view: identity/ownership, support group, customer/site/contract and SLA commitments, SLO trends, open counts, CSAT, KCS/PIRs, vulnerability exposure, CMDB health, derived attention/risks, dependency map, backlog/recent activity and linked improvement actions. The read model shares its service aggregation with the service-owner report and respects existing asset visibility/scoping. See [`docs/service-profiles.md`](docs/service-profiles.md).
- **Service level management and owner reporting.** One tenant SLA matrix by CI business criticality × environment (`sla_levels.json`), tenant business calendars/policy and the SLA & calendars workspace (`#/sla`), plus a service-owner report with CMDB health (CI refresh, EOL, vendor support, compliance expiry), current vs last-year SLO trends, KCS coverage gaps, vulnerability findings, customer satisfaction (owned scope and per-service CSAT from linked incident feedback) and a complete deduplicated backlog. Every incident/change/problem/service-request backlog row links to its normal detail view (or service-request dialog). The improvement page CSAT summary is tenant-wide; per-service satisfaction is scoped to incidents linked to each owned service CI. UI: SLA levels are a Data management tab (`#/data?tab=sla`); calendars/policy/alerts live at `#/sla`; manager reports live under Reports (`#/reports`, `#/reports/operations`, `#/reports/improvement`).
- **Advanced CMDB / DCIM.** CI types for rooms, racks, networks, switches, databases and applications; CI dependencies; network IDs/interfaces; custom fields; compliance flags and expiry dates; rack/room capacity and slot-overlap validation; room country plus cascading **country → location → room** DCIM filters and plain object search; accurate rack-unit grid placement; drag/drop server/switch moves with a confirmation popup and visual move feedback (`#/dcim`). Empty rack slots can create a new CI directly in place (prefilled rack/U/height) or place any existing server/switch — including unracked devices shown in the draggable unracked pool or devices in another rack/room. Network interfaces and custom fields are editable as add/remove rows (custom fields as name/value lines) and displayed readably in CI details, while still persisted as JSON for APIs/reporting.
- **Tenant data management and change calendar.** `app:tiny_tickets:data_admin` manages tenant custom categories per object type and tenant option lists (locations, countries, service hours, availability/SLA targets, vendors, operating systems, environments and service catalogue items) while the base catalogue/lists stay immutable; change creation shows an eight-day nearby-change calendar day strip.
- **Contacts, requester autocomplete and people links.** Tenant users have job title, phone and location (LDAP attributes `title`, `telephoneNumber` and `physicalDeliveryOfficeName` are mapped by default and configurable per directory). Requester name/email fields on staff-created incidents/service requests autocomplete from active tenant users and fill contact fields; names throughout detail views/timeline link to a contact card. Requirements contact details (job title, phone, location) are stored on incidents and service requests.
- **Opened-by-me filters and client-friendly views.** Incidents have an **Opened by me** filter plus an **Archived** scope selector; changes, problems, service requests and knowledge have equivalent **Opened by me / Authored by me** controls. Requester incident lists are simplified to status/search and their own incidents.
- **Tenant-scoped data tree and yearly archive for closed history.** Generation-2 JSON layout stores each tenant under `data/tenants/<tenantId>/` (archives under `data/tenants/<tenantId>/archive/<year>/<type>.json`). Terminal incidents/changes/problems/service requests older than a retention window move via `php bin/archive-records [--days=90] [--dry-run]`, keeping active files small. Archived records remain openable by link but are read-only; incident lists default to hiding archived rows. Existing flat generation-1 data migrates offline with `php bin/migrate-json-layout`. See [`docs/archiving.md`](docs/archiving.md) and [`docs/storage.md`](docs/storage.md).
- **Protected attachments.** Incidents, changes, problems, service requests, knowledge articles and configuration items support allow-listed file attachments stored privately outside the web root, with entity/tenant authorization, content/MIME verification, SHA-256 integrity checks on download, CSRF protection, safe `attachment` download headers, sanitised filenames and uploader/manager-only deletion. See [`docs/attachments.md`](docs/attachments.md).
- **Dark mode by default** with a persistent light-mode toggle.
- **Data-driven JSON forms.** Form layouts, validation hints, options and conditional visibility come from per-type files in `config/forms/*.json` and are rendered in the browser by `ui/form-renderer.js`. New form files are auto-discovered by `FormRegistry`; there is no hardcoded form allow-list.
- **JavaScript-assembled UI.** The server returns only a minimal HTML shell; navigation, pages, tables, modals and the shell are assembled in the browser from ES modules.
- **No demo data.** A fresh installation is empty until the setup wizard runs.

## Quick start

**Try the shipped demo tenant:** the setup wizard offers a *Create a sample demo tenant* checkbox (ticked by default) which adds a separate “Northwind Technology Group (Demo)” workspace alongside your own tenant; switch to it in the tenant menu and sign in with `demo@northwind.example / demo` (or add it later with **Tenants → Add demo tenant**, `php bin/seed-demo --tenant`, or seed a fresh install with `php bin/seed-demo`). The demo tenant includes customer organisations (the tenant company as its own customer plus external clients), contracts with SLA overrides, 9 capability-demonstrating routing rules, a 100-server DCIM estate with unracked devices and slot create/place flows, continual-improvement data (CSAT responses/pending invitations, PIRs and overdue/completed improvement actions), and standing **Feature verification** fixtures for Scope Crepe (verification project `VER` with every work item type/status/priority, sprints, standup, ceremonies and pointers) and Doc Drawer (restricted verification drawer `VER` with every workflow state, ACL principal type, versioned file and inline image). It can be permanently deleted from **Tenants** together with all its records and attachment blobs. The demo also contains standing verification fixtures: the Scope Crepe `VER` Feature verification project, the restricted Doc Drawer `VER` Feature verification drawer (all revision/workflow states, ACL principals, OpenDocument/versioned file and inline image fixtures) and shared task/checklist + approval-chain fixtures attached to demo records. See [`docs/demo.md`](docs/demo.md) for the full seeded dataset and sandbox deployment/reset notes.

Requirements:

- PHP 8.1 or newer (tested on PHP 8.3) with the `json`, `session`, `openssl` and `mbstring` extensions.
- A writable data directory (created automatically on first run).

From the project root:

```sh
php -S 127.0.0.1:8080 -t public public/router.php
```

Open <http://127.0.0.1:8080>. The setup wizard creates the first tenant, its authentication source (local accounts or LDAP/Active Directory), the first support group, the master administrator local account and a default mail queue, and generates the application secret. There is no default login and no seeded data.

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
| `TINY_TICKETS_DATA_DIR` | `<project>/data` | Directory for all JSON data, locks and logs. Relative paths resolve against the installation root so CLI and web share the same tree. |
| `TINY_TICKETS_URL` | auto-detected | Public base URL used to build links in emails, including any subdirectory prefix (for example `https://tickets.example.org/tickets`). |
| `TINY_TICKETS_APP_TOKEN_TTL` | `300` | Lifetime in seconds (1–3600) of short-lived delegated cross-app tokens issued by `POST /api/platform/app-tokens/exchange`. |
| `TINY_TICKETS_BASE_PATH` | auto-detected | URL path prefix when installed in a subdirectory (for example `/tickets`). Detected from `SCRIPT_NAME`; set explicitly if routing is rewritten unusually. |
| `TINY_TICKETS_DEBUG` | `false` | When true, HTTP 500 responses include exception class, message, file and line in `error.details`. |
| `TINY_TICKETS_AUTH_BASIC` | `true` | Enable HTTP Basic / Apache Basic authentication verified against the user's configured backend (local password hash or LDAP bind). Set to `0` to disable it. |
| `TINY_TICKETS_AUTH_BASIC_REALM` | `Tiny Tickets` | Realm name used in the `WWW-Authenticate: Basic` challenge on invalid Basic credentials. |


SMTP/IMAP credentials, SASL/TLS settings, retries and filter plugins live in the separate mail agent configuration ([`docs/mail-agent.md`](docs/mail-agent.md)); core only stores tenant mail queues and the outbox.

If `TINY_TICKETS_URL` is empty, the base URL for email links is detected from the request (`Host` header, HTTPS / `X-Forwarded-Proto` and the detected subdirectory base path). Set `TINY_TICKETS_URL` explicitly in production so email links are always correct.

## Authentication providers (Basic, Apache, LDAP/AD, API tokens)

**Interactive login:** `POST /api/auth/login` finds the tenant-bound local user by email and verifies credentials with `CredentialVerifier`. Local accounts (`authSource: local`) use `password_verify` against the hash in `secrets.json`; LDAP/AD accounts (`authSource: ldap`) authenticate by simple bind against their tenant's configured directory connection (`DirectoryService` → `LdapClient`, supporting LDAPS or StartTLS with TLS verification). A successful login establishes a session + CSRF token.

**HTTP Basic:** send `Authorization: Basic base64(email:password)` (for example `curl -u user@example.org:password`). `BasicAuthProvider` uses the same `CredentialVerifier`, so both local and LDAP users work and Basic attempts share the login throttle. Rejected credentials return `401 invalid_basic_credentials` as JSON **without** a second `WWW-Authenticate` challenge, avoiding browser prompt loops when Apache already challenges the request. Basic credentials are only used to establish a new session when no Tiny Tickets session exists; an established session (for example via the login form) is authoritative even if the outer Apache credentials differ. `/api/auth/session` returns `200 {authenticated:false}` for invalid Basic credentials and before setup, so the setup wizard/login page is never blocked by an Apache Basic fence.

**Apache Basic Auth:** when Apache authenticates and sets `REMOTE_USER`, Tiny Tickets accepts the request only when Apache also forwards the Basic credentials (`CGIPassAuth On` or equivalent), `REMOTE_USER` equals the Basic username (use the user's email address), and the forwarded password verifies against the user's backend. An Apache htpasswd/LDAP front gate with a different password is rejected. Apache LDAP can be used as an outer fence; Tiny Tickets still verifies the user backend unless Basic is disabled.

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

Add `Alias /tickets /var/www/tiny-tickets/public` above the `<Directory>` block to serve the same install under a subdirectory. The SPA completes the CSRF-protected flow with the browser's Basic credentials and its normal session cookie. Direct non-browser Basic API clients should use a cookie jar and the CSRF token from `/api/auth/session` or `/api/auth/context` for mutating requests, or use a Bearer API token instead.

**Per-tenant LDAP/AD and identity provider abstraction:** `UserDirectoryProviderInterface` (`type`, `supports`, `authenticate`, `lookup`, `resolveSource`) is implemented by `LocalUserDirectoryProvider` and `LdapUserDirectoryProvider`; `UserDirectoryManager` selects the provider by user/tenant and enforces the one-namespace rule. A tenant with a configured directory uses LDAP for every tenant user — people (including tenant administrators) and service accounts alike. Master administrators are global accounts above tenants and are always local installation-level accounts, outside every tenant namespace. In a local tenant all accounts are local. When provisioning an LDAP tenant account (including a service/API-only account), Tiny Tickets verifies that the selected DN actually exists in the directory (base-object LDAP lookup) and rejects missing entries. Master administrators or tenant administrators with `core:admin.auth` configure the directory connection per tenant (setup wizard step, Setup → Authentication / Workspace & directory, or API), test it and switch the tenant backend; they look up directory entries and provision them as `authSource: ldap` users with an `externalId` DN; tenant administrators can provision non-admin directory users in an LDAP tenant. Bind passwords are encrypted at rest with AES-256-GCM using the application secret; only a sanitized config (`hasBindPassword`) is returned by the API. Only master administrators grant `core:tenant_administrator`/`core:master_administrator`; directory settings/backend switching require master or `core:admin.auth` for the tenant. The built-in LDAP client is a dependency-free BER implementation for simple bind + subtree search (no PHP ldap extension); directory configs are stored in `tenant_directories.json`.

**Service accounts / API-key-only accounts:** users have `accountType: person|service` and an `apiOnly` flag. Selecting `service` forces `apiOnly: true` and clears any password hash; API-key-only/service accounts are rejected by form login, HTTP/Apache Basic, LDAP bind and session establishment (`CredentialVerifier`/`AuthService`), and authenticate only with `Authorization: Bearer tt_…` API tokens. In an LDAP tenant service accounts are still provisioned from a directory entry (external DN) and only switch to token-only access after provisioning; in a local tenant they are local passwordless tenant records. Service accounts are ordinary tenant users derived solely by their flags/roles: if their roles and support-group membership qualify they can be assigned incidents, be routing candidates, own CIs and count as support-group members — only authentication is restricted to API tokens.

**API tokens (application/Bearer auth):** accounts can have hashed API tokens managed under **Users & roles → API tokens** (plaintext `tt_…` shown once, SHA-256 hash stored). Requests with `Authorization: Bearer tt_…` authenticate without a session/CSRF token, are bound to the owning user's tenant, inherit the user's roles and are restricted by token type: `full` (inherit roles), `mail_gateway` (`core:mail.agent`, requires `core:message_gateway` role), `sale_sail_inbound` (`app:sale_sail:inbound.receive`), `sale_sail_mail_gateway` (`app:sale_sail:mail.agent`), `ci_register` (`app:tiny_tickets:ci.register` only) and `ci_register_update` (`app:tiny_tickets:ci.register` + `app:tiny_tickets:ci.updateAny`). Invalid bearer requests do not fall back to a session. Service accounts are created with `accountType: service` and are forced API-key-only.

**Pluggable provider architecture:** `src/Auth/AuthProviderInterface.php` defines `name()`, `credentialsFingerprint(Request)` and `authenticate(Request): ?UserDTO`; `AuthManager` holds ordered providers registered in `App::makeAuthManager()`. Additional SSO/OIDC providers can be added without touching controllers or the UI.

Basic authentication is disabled when `TINY_TICKETS_AUTH_BASIC=0`. Always serve Basic authentication over HTTPS.

## Architecture

```text
config/
  config.php            runtime configuration and environment variables
  itsm/                 per-domain ITSM definitions (app, roles, permissions, incidents, changes,
                         assets, problems, service_requests, knowledge, slm, routing, shared)
  forms/*.json          per-type form templates auto-discovered by FormRegistry
bin/
  mail-agent            outbound SMTP agent + IMAP DSN/bounce checker (CLI)
  mail-inbound-agent    optional NOT RECOMMENDED skeleton inbound agent
  ci-discovery          CI discovery / autoregistration CLI
  seed-demo             seed the full ~100-server demo tenant (demo@northwind.example / demo login)
  migrate-storage       offline JSON -> SQLite migration (dry-run by default, --apply, --replace; see docs/storage.md)
  archive-records       move old closed records into data/tenants/<tenantId>/archive/<year>/ (cron-friendly)
  migrate-json-layout   offline migration from flat generation-1 JSON files to tenant-scoped generation-2 layout
plugins/
  nmap_discover.py      example discovery plugin using nmap OS/service fingerprinting
public/                 web root
  index.php             front controller: security headers, HTML shell, /api dispatch
  router.php            router script for the PHP built-in server
  .htaccess             Apache rewrite to index.php
  assets/
    css/app.css
    js/
      app.js            browser entry point; registers routes from the module registry
      modules/          frontend module registry (routes, lazy pages, navigation per subsystem)
      theme-init.js     applies saved theme before first paint
      core/             dom, http, router, store, theme
      data/             data-source.js (HttpDataSource), index.js (shared dataSource)
      pages/            page orchestration; forms are rendered from config/forms/*.json
      dto/definitions.js  JSDoc DTO shapes
      transformers/     view-models.js (DTOs -> view models)
      ui/               form-renderer, table, modal, shell, page-error, ticket-widgets
      config/navigation.js  permission-filtered sidebar built from the module registry
    vendor/             locally bundled Bootstrap, Bootstrap Table, Bootstrap Icons, jQuery
src/                    PSR-4-style namespace TinyTickets (src/Autoload.php)
  App.php               composition root: shared repositories/services, module registry and auth providers
  Modules/              backend module descriptors registered via ModuleRegistry (routes + metadata)
  Forms/FormRegistry.php auto-discovers config/forms/*.json templates
  Auth/                 AuthProviderInterface, AuthManager, BasicAuthProvider, CredentialVerifier,
                        UserDirectoryProviderInterface, LocalUserDirectoryProvider,
                        LdapUserDirectoryProvider, UserDirectoryManager, LdapClient, LdapException
  MailAgent/            CLI agent runtime: AgentRunner, InboundAgentRunner, SmtpClient, ImapClient,
                        ApiClient, MimeBuilder, FilterRunner, MessageParser
  CiDiscovery/          DiscoveryRunner for bin/ci-discovery
  Contracts/            repository interfaces (including mail queues and tenant directories)
  Data/Json/            JsonFileStore and JSON repositories
  Dto/                  typed data transfer objects
  Transformers/         output/input transformers (tickets, assets, changes, users, groups, outbox, ...)
  Services/             Auth, Directory, Setup, Ticket, Sla, Group, User, Tenant, RoutingRule,
                        Asset, Change, Notification, MailQueue, MailAgent, Privacy, Meta, LoginThrottle
  Routing/RoutingEngine.php
  Mail/templates/       notification email templates (customer + staff) rendered by core
  Controllers/          thin HTTP controllers
  Core/                 Request, Response, Router, Session, HttpException
  Support/              Dates, Html, Ids, Input, ItsmConfig, Roles, Crypto
tests/run.php           dependency-free test suite
docs/                   mail-agent.md, ci-discovery.md, roles-and-directory.md,
                        problem-management-next-release.md, archiving.md, attachments.md,
                        change-templates-and-calendar.md, release-management.md, sla-calendars.md, continual-improvement.md, tenant-transfer.md,
                        customers.md, views.md, vulnerabilities.md
data/                   runtime JSON documents and locks (not web-served)
```

**Backend layering**

1. **Contracts** (`src/Contracts`) define persistence interfaces: `UserRepositoryInterface`, `TenantRepositoryInterface`, `GroupRepositoryInterface`, `AssetRepositoryInterface`, `TicketRepositoryInterface`, `ChangeRepositoryInterface`, `RoutingRuleRepositoryInterface`, `OutboxRepositoryInterface`, `MailQueueRepositoryInterface`, `TenantDirectoryRepositoryInterface`, `SequenceRepositoryInterface`.
2. **Data/Json repositories** implement those interfaces over `JsonFileStore`. The store guards every file with a sibling `.lock` file (`flock` shared for reads, exclusive for mutations), writes to a temporary file and replaces the target atomically with `rename()`.
3. **DTOs** (`src/Dto`) carry typed aggregates between layers.
4. **Transformers** (`src/Transformers`) convert DTOs to API view models (output) and normalise raw create/update input (`TicketInputTransformer`, `AssetInputTransformer`, `ChangeInputTransformer`). Presentation labels, SLA state, capability flags and full/basic visibility filtering are computed here.
5. **Services** (`src/Services`) hold business rules: workflow, SLA, routing (`Routing/RoutingEngine`), scoped access checks, setup, authentication/LDAP (`Auth/`, `DirectoryService`), asset/CMDB lifecycle, change approval and collision handling, message queues/outbox (`NotificationService`, `MailQueueService`, `MailAgentService`) and privacy. Network mail I/O lives only in `src/MailAgent/` CLI agents.
6. **Controllers** are thin: they authenticate, read the request, call a service/transformer and return `Response::json()`.

**Browser layering**

- `assets/js/data/index.js` creates the shared `HttpClient` and exports `dataSource = new HttpDataSource(http)`. This is the **only** place pages fetch from; they never call `fetch()` directly.
- `assets/js/data/data-source.js` defines `HttpDataSource` with one method per backend operation (for example `listTickets`, `getTicket`, `updateTicket`, `addComment`, `testRouting`, `unsubscribe`).
- `core/` provides HTML escaping and toasts (`dom.js`), JSON HTTP + CSRF + error normalisation (`http.js`), hash routing (`router.js`), session/permission state (`store.js`) and theme handling (`theme.js`).
- `dto/definitions.js` holds JSDoc typedefs kept in sync with the PHP DTOs; `transformers/view-models.js` turns DTOs into display models.
- `ui/form-renderer.js` renders JSON form templates, `ui/table.js` wraps bootstrap-table, `ui/modal.js` provides dialogs, `ui/shell.js` builds authenticated and public layouts, and `pages/*.js` implement each screen. `config/navigation.js` defines the sidebar; it is filtered by permissions.

**Replacing the backend or frontend**

- **Backend:** implement the `src/Contracts/*` interfaces with another storage backend, then rewire the corresponding lines in the composition root `src/App.php` (repositories). Services, controllers and the API shape stay unchanged. Mail transport is externalised to `bin/mail-agent` / the agent API.
- **Frontend:** implement a class with the same methods as `HttpDataSource` and export it as `dataSource` from `public/assets/js/data/index.js`. Pages and UI components need no changes.

## Data files

Everything is stored in the data directory (`data/` by default). Current JSON layout generation 2 keeps global files at the root (`secrets.json`, `tenants.json`, `rate_limits.json`, `jobs.json`) and stores all tenant-scoped documents under `tenants/<tenantId>/` (including per-tenant `archive/<year>/` and `counters.json`). Each JSON file is a document with a `version` field and a sibling `.lock` file. Files are written with mode `0660`; `secrets.json` is restricted to `0600` on POSIX hosts. Existing flat generation-1 installations are converted offline with `php bin/migrate-json-layout` (no runtime compatibility reader). See [`docs/storage.md`](docs/storage.md).

The table below lists `secrets.json`, `tenants.json` and `rate_limits.json` at the data root; all other files live inside `tenants/<tenantId>/`.

| File | Contents |
| --- | --- |
| `secrets.json` | Application secret and user database with role assignments, auth source/external id and hashed API tokens (not web-served). |
| `jobs.json` | Global (root-level) durable background job queue for the JSON backend: redacted payloads, leases, attempts/backoff, results, errors and idempotency keys; not exported in tenant bundles; tenant jobs purged on cascade deletion. SQLite uses the indexed `jobs` table. |
| `tenants.json` | Tenant records: id, name, slug, support email, timezone, brand colour, timestamps. |
| `groups.json` | Support groups: id, tenantId, name, code, description, email, routing strategy/cursor, active flag. |
| `assets.json` | Configuration items (services, software, servers): ITIL attributes, type-specific fields, lifecycle status and decommission record. |
| `changes.json` | Change requests: classification, plans, schedule window, affected `assetIds`, workflow status, approval/implementation/cancellation fields and audit events. |
| `change_templates.json` | Tenant change templates / standard change models: defaults, prefilled plans, optional weekly UTC schedule, `preApproved`, active flag and version. |
| `change_calendar_windows.json` | Change freeze/blackout and maintenance windows: name, type, UTC start/end, description, optional CI ids and active flag. |
| `releases.json` | Releases/deployments: `REL-…` reference, name/version, owner/support group, status, UTC planned window, optional maintenance window, linked changes, go/no-go checklist, actual start/end, outcome (`deployed`/`rolled_back`/`failed`), notes, rollback reason, verification result, linked incidents and audit events. |
| `feedback.json` | Post-closure CSAT invitations/responses: ticket snapshot, status, expiration, score, resolved flag, comment, contact consent and submission timestamp. |
| `pirs.json` | Post-incident reviews: linked incident, status, summary, timeline notes, root cause, what went well/poorly, lessons learned, facilitator and publish date. |
| `improvement_actions.json` | Continual improvement register: source, owner, priority, status, due date, benefit, progress notes and completion timestamp. |
| `problems.json` | Problem records: statement, category, priority, owner/group, linked incidents/changes/CIs, workaround, root cause, resolution notes and timeline events. |
| `service_requests.json` | Service request records: catalogue item, requester, approval/fulfilment state, notes, pricing/quantity/product snapshot metadata and timeline events. |
| `work_plaza_products.json` | Work Plaza-owned user product/subscription inventory: offering/product key, active/removed status, quantity, pricing lines, source/removal request references, removal catalogue mapping, lifecycle timestamps and manager adjustment events. |
| `sale_sail_companies.json` | Sale Sail isolated prospect companies: name, website, industry, location/contact fields, status/source, Tiny Tickets converted organisation id and timestamps. |
| `sale_sail_contacts.json` | Sale Sail isolated prospect contacts: company link, name, email/phone/title, notes, source and Tiny Tickets converted contact id. |
| `sale_sail_campaigns.json` | Sale Sail campaigns: name, product/portfolio, call context, owned call script, info materials, info-package email template, key messages, objection handling and timestamps. |
| `sale_sail_leads.json` | Sale Sail leads: campaign link, company profile (industry, employees, turnover, profit trend, key people), contact fields, personal company/contact notes, call-script override, referrer fields, source/status/rating, owner, value/currency (EUR default), call reason/interest/needs, timeline/budget, current solution/incumbents, stakeholders, notes, next step, next-action type/time, best call time, call attempts, do-not-call flag, callback timestamp, checklist state, converted Tiny Tickets links and contact timestamps. |
| `sale_sail_opportunities.json` | Sale Sail opportunities: optional lead link, company/contact, stage, amount/currency, probability, expected close, owner, checklist state, win/loss reason, closed timestamp and converted Tiny Tickets customer/contract links. |
| `sale_sail_activities.json` | Sale Sail calls, emails, info emails, offerings, follow-ups, meetings, notes, tasks and onboarding tasks: lead/opportunity links, subject/body, direction, due/completed timestamps, owner, source and external Message-ID dedupe key. |
| `sale_sail_mail_threads.json` | Sale Sail CRM mail conversation threads: subject, lead/opportunity/company/contact links, owner, last-message time/count and timestamps. |
| `sale_sail_mail_messages.json` | Plain-text Sale Sail mail messages (`bodyText` only, no HTML): thread/account/sender/recipient fields, RFC `messageId`/`inReplyTo`/`references`, draft/queued/leased/sent/failed/received state, lease/attempt/error/delivery timestamps and source. |
| `sale_sail_mail_settings.json` | Tenant Sale Sail mail policy: default shared sender account id, explicit allowed inbound domains, unknown-sender policy (`create_lead`/`ignore`), update actor/time. |
| `sale_sail_mail_agents.json` | Sale Sail mail-agent heartbeat records (agent name/version/accounts/last seen); operational only, never exported. |
| `knowledge.json` | KCS knowledge articles: title, summary, body, category, `audience` (`internal` agents-only default or `end_user` for Work Plaza Help), tags, linked CIs, lifecycle state and events. |
| `sla_levels.json` | Per-tenant SLA matrix by CI business criticality and environment (response/resolution minutes and availability target). |
| `sla_calendars.json` | Tenant SLA business calendars: name, IANA timezone, 24/7 flag, weekly working intervals, holiday dates, default/active flags and optional support-group/CI/contract assignments. |
| `sla_policies.json` | Tenant SLA policy: incident/request/change pause statuses, service-request response/fulfilment targets by priority, change implementation targets by type and near-breach threshold. |
| `sla_alerts.json` | Idempotent near-breach/breach escalation log keyed by entity, clock and threshold with due/remaining details and queued outbox message reference. |
| `tenant_categories.json` | Tenant custom categories per object type; immutable base categories come from `config/itsm/*.json`. |
| `customer_organisations.json` | Customer organisations: name/code/status, account manager, description, LDAP source/directory scope. |
| `customer_contacts.json` | Customer contacts: organisation, optional linked tenant user, name/email/phone/title/location, VIP, preferred contact, LDAP DN. |
| `customer_sites.json` | Customer sites: organisation, name, country/location/address, timezone, service hours. |
| `customer_contracts.json` | Customer contracts/entitlements: reference, status, term dates, support hours, availability, incident SLA overrides and covered CIs. |
| `views.json` | Saved shared/private cross-entity views: sections, filters, owner, icon, shared default flag. |
| `view_preferences.json` | Per-user personal default view selection (tenant + user + view id). |
| `vulnerabilities.json` | Generic imported vulnerability definitions (CVE/identifier, severity/CVSS, affected CPE product/version ranges, references, source). |
| `archive/<year>/*.json` | Per-tenant archived closed/cancelled/completed records partitioned by terminal year; excluded from normal active searches but resolvable by id and read-only. |
| `attachments.json` | Attachment metadata: id, tenant, entity type/id, sanitised filename, MIME, extension, size, SHA-256, description, uploader and timestamp. Binary blobs live in `attachments/` with generated ids and deny-all `.htaccess` (never committed). |
| `tenant_value_lists.json` | Tenant custom option-list entries (locations, service hours, availability targets, vendors, operating systems, environments, service catalogue, Work Plaza catalogue categories with icon/colour/order); base entries come from `config/itsm/*.json`. |
| `tickets.json` | Incident aggregates including requester details and email preference, classification, assignment, linked `assetIds`, SLA state, comments and timeline events. |
| `routing_rules.json` | Ordered routing rules with match mode, conditions, target group and assignment strategy. |
| `outbox.json` | Queued, leased, sent and failed mail records with recipient, subject, rendered bodies, queue/message ids, lease state, attempts, transport and error. |
| `privacy_requests.json` | Tenant privacy/GDPR data-subject requests: reference, type, requester contact, status/verification/deadline metadata, requester-visible and internal audit events, erasure preview, prepared export metadata/bundle (temporary, expires) and intake rate-limit buckets. Export bundles are stripped on tenant export/clone. |
| `privacy_restrictions.json` | Tenant requester-email processing/email suppression restrictions applied through privacy requests and checked by outbound notification composition. |
| `counters.json` | Per-tenant sequence counters (stored inside each tenant directory) for incidents, CIs, changes, releases, problems, service requests and knowledge articles (`INC-000001`, `CI-000001`, `CHG-000001`, `REL-000001`, `PRB-000001`, `SR-000001`, `KB-000001`). |
| `rate_limits.json` | Hashed sign-in throttle buckets (keyed by hash of IP + email). |
| `mail_queues.json` | Tenant mail accounts (legacy filename): name, 1:1 mailbox/From email, enabled/default/outbound/inbound capability flags and timestamps. |
| `tenant_directories.json` | Per-tenant LDAP/AD connection config, auto-provisioning/organisation/group attributes and AD group → role mappings; bind password encrypted with AES-256-GCM (not plaintext). |
| `mail_agents.json` | Last heartbeat metadata reported by mail agents (name, version, accounts, last error, last seen). |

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
      "passwordHash": "<password_hash() digest or empty for LDAP users>",
      "roles": ["core:master_administrator"],
      "assignments": [
        {"role": "core:master_administrator", "scopeType": "tenant", "scopeId": null}
      ],
      "groupIds": ["grp_…"],
      "authSource": "local",
      "externalId": null,
      "directoryId": null,
      "accountType": "person",
      "apiOnly": false,
      "active": true,
      "createdAt": "…",
      "updatedAt": "…",
      "lastLoginAt": null,
      "apiTokens": [
        {"id": "tok_…", "name": "mail-agent-1", "type": "mail_gateway",
         "abilities": ["core:mail.agent"], "tokenHash": "<sha256>", "createdAt": "…", "lastUsedAt": null}
      ]
    }
  ]
}
```

The file holds password hashes (not plaintext passwords), scoped role assignments, support-group memberships, hashed API tokens, optional LDAP linkage, plus the application secret used to sign unsubscribe tokens and encrypt directory bind passwords. It lives outside `public/` and is never served by the web server. `data/.htaccess` additionally denies all access if a host is misconfigured. Plaintext passwords and plaintext API tokens are never stored, and the API never returns `passwordHash` or token hashes.

## ITSM rules

All values below come from the `config/itsm/*.json` fragments.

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
| CI type | `service`, `software` or `server` (from `assetTypes` in `config/itsm/assets.json`). |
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

- Staff roles with `app:tiny_tickets:tickets.update` can relate an incident to zero, one or more CIs in the incident create/edit form. Requesters cannot link CIs through the API. Linked CIs are shown in the incident sidebar as summaries (name, CI number, type, lifecycle and criticality) and `ci_links_changed` audit events (staff-only) record added/removed links.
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
| — | Create | `draft` | `app:tiny_tickets:changes.manage` (app:tiny_tickets:change_coordinator, app:tiny_tickets:change_manager, core:master_administrator). |
| `draft` / `rejected` | Submit (`POST /api/changes/{id}/submit`) | `submitted` | `app:tiny_tickets:changes.manage`. Clears any previous decision. |
| `submitted` | Approve (`POST /api/changes/{id}/approve`) | `approved` | `app:tiny_tickets:changes.approve` (app:tiny_tickets:change_manager, core:master_administrator), **not the creator**, and only when there are no collisions. Optional note up to 500 chars. |
| `submitted` | Reject (`POST /api/changes/{id}/reject`, `{reason}`) | `rejected` | `app:tiny_tickets:changes.approve`, **not the creator**. Reason 3–500 chars required. |
| `submitted` | Edit (`PATCH`) | `submitted` | `app:tiny_tickets:changes.manage`; useful to resolve collisions before approval. |
| `approved` | Start (`POST /api/changes/{id}/start`) | `in_progress` | `app:tiny_tickets:changes.manage`; blocked while collisions exist. |
| `in_progress` | Complete (`POST /api/changes/{id}/complete`, `{outcome, implementationNotes?}`) | `completed` or `failed` | `app:tiny_tickets:changes.manage`; `outcome` is `completed` or `failed` (failed/rolled back). Notes up to 2,000 chars. |
| `draft` / `submitted` / `approved` | Cancel (`POST /api/changes/{id}/cancel`, `{reason}`) | `cancelled` | `app:tiny_tickets:changes.manage`; reason 3–500 chars required. |

`app:tiny_tickets:changes.manage` is granted to `app:tiny_tickets:change_coordinator`, `app:tiny_tickets:change_manager` and (by wildcard) `core:master_administrator`. `app:tiny_tickets:changes.approve` is granted to `app:tiny_tickets:change_manager` and `core:master_administrator`. Scoped assignments (queue/CI) restrict which changes a user can see/manage/approve; change roles have no incident or asset-management permissions unless combined with another role.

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

Full-scope users (`app:tiny_tickets:changes.viewAll`) see changes in scope with creator, type, status, risk, impact, schedule window, affected CIs, collision count and links to the detail page. The overview includes Current / Upcoming / Past / Collisions counters.

**Who sees what**

- **Full (`app:tiny_tickets:changes.viewAll`):** `app:tiny_tickets:change_coordinator`, `app:tiny_tickets:change_manager`, `core:master_administrator` — changes in assignment scope (tenant, support queue or CI) with full detail: description, reason, plans, schedule, affected CIs, approval/implementation/cancellation info, collision list, capability flags and audit timeline (`change_created`, `change_updated`, `change_submitted`, `change_approved`, `change_rejected`, `change_started`, `change_completed`, `change_failed`, `change_cancelled`).
- **Basic for CI owners (everyone else, based on ownership rather than role):** a user who is recorded as `ownerId` on an affected CI sees `approved`, `in_progress`, `completed` and `failed` changes affecting **their own CIs only**. The basic projection exposes reference, title, description, reason, type, status, risk, impact label, planned start/end and only the owned affected CIs. It never includes implementation/rollback/test plans, approvals, decisions, collision data, audit events or other CIs. Draft, submitted, rejected and cancelled changes are hidden from CI owners. The **My CI changes** overview uses the same Current / Upcoming / Past grouping.
- **My CIs:** users without `app:tiny_tickets:assets.view` who own CIs get a read-only **My CIs** page with detailed CI information (lifecycle, classification, environment, location, linked incidents within their scope) and no edit/decommission actions. Staff with `app:tiny_tickets:assets.view` use the full Assets & CIs page. CI owners can be any tenant user, including requesters.

### Priority matrix

Priority is derived from impact (rows) and urgency (columns):

| Impact \ Urgency | High | Medium | Low |
| --- | --- | --- | --- |
| **High** | `critical` | `high` | `medium` |
| **Medium** | `high` | `medium` | `low` |
| **Low** | `medium` | `low` | `low` |

`majorIncident: true` forces priority to `critical` (P1) regardless of the matrix.

### SLA policy

Tenant business calendars (`sla_calendars.json`) define weekly working intervals in an IANA timezone, holidays and assignments to contracts, CIs/services and support groups; tenants without calendars keep the legacy 24/7 UTC behaviour. Incident targets use contract/customer entitlement → service/CI SLA matrix → priority defaults, while service requests and changes use the tenant SLA policy maps. `#/sla` (API `/api/sla-calendars`, `/api/sla-policy`, `/api/sla-alerts`) manages calendars, policy and alerts; ticket/service-request/change detail shows the effective policy source, calendar and pause history. `php bin/sla-check` detects near-breach/breach thresholds idempotently and queues staff escalation pointers through the outbox. See [`docs/sla-calendars.md`](docs/sla-calendars.md).

| Priority | Label | Response target | Resolution target |
| --- | --- | --- | --- |
| `critical` | P1 · Critical | 15 minutes | 240 minutes (4 hours) |
| `high` | P2 · High | 30 minutes | 480 minutes (8 hours) |
| `medium` | P3 · Medium | 120 minutes | 1440 minutes (24 hours) |
| `low` | P4 · Low | 480 minutes | 2880 minutes (48 hours) |

- Targets are copied onto the ticket when it is created.
- The first public reply from staff (a user with `app:tiny_tickets:tickets.update`) stops the response clock; resolving or closing also stops it if it has not already been stopped.
- Moving to `on_hold` (or another configured incident pause status) pauses only the resolution clock. Leaving it adds the paused duration to the resolution due date and records pause history/events.
- Reopening adds the time spent `resolved` or `closed` back to the resolution due date, so waiting on the requester does not count against SLA.
- Changing priority recalculates both targets from `createdAt`, preserving accumulated paused time.
- Cancelled incidents are never reported as breached; their resolution state is `cancelled`.
- A pending resolution is flagged `atRisk`/near breach when it is not paused and the remaining time is at most the larger of 15 minutes or the configured near-breach percentage (default 20%) of the resolution target.

### Roles, scopes and capabilities

Role definitions live in `config/itsm/roles.json` and permission grants in `config/itsm/permissions.json`; role assignment semantics, BMC Helix-style naming and directory integration are documented in [`docs/roles-and-directory.md`](docs/roles-and-directory.md).

| Role | Scope | Capabilities |
| --- | --- | --- |
| `core:master_administrator` | Global (above tenants) | Wildcard `*`; creates tenants, configures per-tenant LDAP/AD, appoints tenant/master administrators and switches tenant context. Records have `tenantId: null` and are not tenant users. |
| `core:tenant_administrator` | Tenant | Normal tenant user (local in local tenants, LDAP in LDAP tenants), never global. `core:admin.users`, `core:admin.groups`, `admin.routing`, `core:admin.notifications`, `core:admin.tenant`, `core:admin.mail`, `app:tiny_tickets:assets.view`/`app:tiny_tickets:assets.manage`, full incident workflow, `app:tiny_tickets:changes.viewBasic`. |
| `app:tiny_tickets:incident_manager` | Tenant / queue / CI | `app:tiny_tickets:tickets.viewAll`, create/update/assign/commentInternal, `app:tiny_tickets:major_incidents.manage`, `core:admin.groups`/`routing`/`notifications`, `app:tiny_tickets:assets.view`/`app:tiny_tickets:assets.manage`, `app:tiny_tickets:changes.viewBasic`. |
| `app:tiny_tickets:incident_coordinator` | Tenant / queue / CI | `app:tiny_tickets:tickets.viewGroup`, create/createOnBehalf/update/assign/commentInternal, `app:tiny_tickets:major_incidents.manage`, `app:tiny_tickets:assets.view`, `app:tiny_tickets:changes.viewBasic`. |
| `app:tiny_tickets:change_manager` | Tenant / queue / CI | `app:tiny_tickets:changes.viewAll`, `app:tiny_tickets:changes.manage`, `app:tiny_tickets:changes.approve` (four-eyes; never own change). |
| `app:tiny_tickets:change_coordinator` | Tenant / queue / CI | `app:tiny_tickets:changes.viewAll`, `app:tiny_tickets:changes.manage`. |
| `app:tiny_tickets:configuration_manager` | Tenant / queue / CI | `app:tiny_tickets:assets.view`, `app:tiny_tickets:assets.manage`, `app:tiny_tickets:changes.viewBasic`. |
| `core:message_gateway` | Tenant | `core:mail.agent` for message-gateway API tokens / `bin/mail-agent`. |
| `app:tiny_tickets:ci_discovery` | Tenant | `app:tiny_tickets:ci.register`, `app:tiny_tickets:ci.updateAny` for discovery/autoregistration tokens. |
| `app:tiny_tickets:service_requester` | Tenant | `app:tiny_tickets:tickets.create`, `app:tiny_tickets:service_requests.create`, `app:tiny_tickets:service_requests.viewOwn` (own submissions only; no KCS/change workspace). |

**Scoped assignments.** Each user record stores `assignments: [{role, scopeType, scopeId}]` where `scopeType` is `tenant` (`scopeId` null), `queue` (support group id) or `ci` (asset id). `roles` is kept as the derived distinct role list for compatibility. Multiple assignments combine additively; for example `app:tiny_tickets:incident_coordinator @ queue:Network Team`, `app:tiny_tickets:configuration_manager @ ci:CI-000001` and `app:tiny_tickets:change_manager @ tenant` on the same user. Legacy single-role/`roles` input creates tenant-scoped assignments; old role keys (`master_admin`, `tenant_admin`, `manager`, `agent`, `change_agent`, `requester`) are canonicalised automatically.

**Administration rules:**

- Only global `core:master_administrator` accounts can create tenants, switch tenant context, grant/revoke `core:master_administrator` or `core:tenant_administrator`, edit other tenant administrators, or configure `tenant_directories.json`. Master records are not tenant-bound (`tenantId: null`) and are excluded from tenant user lists, support groups and CI ownership.
- `core:tenant_administrator` can manage non-administrative users/role assignments inside their tenant (local users in a local tenant; directory-provisioned users in an LDAP tenant); nobody can change their own roles/assignments or deactivate themselves; the last active master administrator cannot be demoted or deactivated.
- Identity namespace is enforced per tenant: a local tenant uses local accounts; a tenant with a configured directory requires every tenant account (people, tenant administrators and service accounts) to be `authSource: ldap` with an `externalId` DN. Global `core:master_administrator` records (`tenantId: null`) sit above tenants and are always local installation accounts. Local interactive accounts need a password meeting the password policy (`password_hash()` stored); LDAP interactive accounts have no local password hash. Service / API-key-only accounts have `accountType: service` or `apiOnly: true`, no interactive password, and can only use bearer API tokens.
- API tokens are per-user, hashed, shown once and restricted by type (`full`, `mail_gateway`, `sale_sail_inbound`, `sale_sail_mail_gateway`, `ci_register`, `ci_register_update`). `full` inherits the user's role permissions; other types require the corresponding role capabilities.

**Visibility and object scopes:**

- **Incidents:** `app:tiny_tickets:tickets.viewAll` at tenant scope sees every incident in the active tenant. Otherwise incidents are visible if the user is the requester, assignee, reporter, member of the routed support group, or has a queue/CI-scoped assignment granting `app:tiny_tickets:tickets.viewAll`/`app:tiny_tickets:tickets.viewGroup`/`app:tiny_tickets:tickets.update` that covers the incident's group or linked CIs. Scoped updates require `app:tiny_tickets:tickets.update` on the ticket's queue/CI (or assignee/reporter); requesters see only incidents whose requester email matches theirs.
- **Configuration items:** `app:tiny_tickets:assets.view`/`app:tiny_tickets:assets.manage` at tenant scope see/manage all CIs. Scoped assignments see only CIs they own, whose support group matches a scoped queue, or whose id matches a scoped CI; owners still get detailed My CIs/basic change information. `app:tiny_tickets:ci.register` tokens can create new CIs; `app:tiny_tickets:ci.updateAny` tokens can list/update any CI in the tenant but cannot decommission.
- **Changes:** full visibility (`app:tiny_tickets:changes.viewAll`) is filtered by assignment scope (tenant, affected CIs' support queues, or affected CI ids); CI owners without change roles still see only basic information for approved/past changes affecting owned CIs. Manage/approve actions require `app:tiny_tickets:changes.manage`/`app:tiny_tickets:changes.approve` in the change's scope and (for approval) a different user from the creator.
- **Tenant isolation:** every repository query and mutation is keyed by tenant id; tenant users cannot read or modify another tenant's data.

## Email, mail queues and GDPR

Core renders and queues notifications but **never talks SMTP or IMAP**. Each tenant has one or more **mail queues** (`mail_queues.json`), each associated 1:1 with one mailbox email address (default `no-reply@<slug>.example`). Messages are stored in `outbox.json` with a stable `messageId` and queue email; a message-gateway agent (`bin/mail-agent`, see [`docs/mail-agent.md`](docs/mail-agent.md)) leases queued messages, sends them via its configured SMTP account, retries transient failures locally, reports sent/failed status and polls IMAP only for mail-daemon DSN/bounce notifications. All outbound messages are **no-reply** (`Reply-To` empty) and point generically to the incident in the UI.

**What triggers an email**

- **Customer (requester only, no CC/BCC):**
  - A new incident acknowledgement, when the requester's `notifyRequester` preference is enabled.
  - Public status changes (assigned, in progress, on hold, resolved, closed, reopened, cancelled).
  - A staff public reply **only when explicitly marked as via email** (`viaEmail: true` on the comment); requesters are never emailed their own replies.
- **Staff notifications (new incident / updates):** active assignee and active members of the incident's support group (who have incident-working permissions), excluding the acting user and requester email. New incidents queue `agent_created` mail; status, assignment/support-group changes and public replies queue generic `agent_update` mail. Internal notes are never emailed, even as staff pointers.
- Customer emails contain only the incident number/title/status, the generic portal/privacy/unsubscribe links, and the public reply text that was explicitly marked as via email. Staff emails contain only the incident pointer/title/status/priority and a portal link.

**What emails never include**

- Internal notes, internal resolution notes, assignee names, routing decisions, linked CI details or other incidents (customer mail).
- Sensitive ticket description/note bodies in staff update mail (it is a generic pointer to sign in).
- Tracking pixels, remote images, rewritten links or marketing content. Templates use inline content and local links.

**Outbox, delivery and retries**

- Outbox statuses: `queued` → `leased` → `sent` / `failed` (expired leases can be reclaimed). Core attempts no direct delivery and has no background retry worker; the mail agent is responsible for SMTP delivery/retries and reports final failures with error text.
- Queueing creates an internal `notification_queued` timeline event; agent `ack` appends `notification_sent`, and agent `fail`/DSN bounce appends `notification_failed` with a failed marker on the ticket. Outbox list responses mask recipients and omit bodies; `canRetry` is true for non-sent messages.
- A user with `core:admin.notifications` can requeue a failed/queued/leased message from the Email log page via `POST /api/notifications/{id}/retry`; requeuing resets it to `queued` with lease/error cleared. Retrying a sent message returns `409 already_sent`.
- IMAP is used by the agent only to scan for delivery-status notifications and report bounces by original `Message-ID`; the optional `bin/mail-inbound-agent` skeleton is **not recommended**, requires a sender-domain whitelist (or, for `saleSailInbound`, fetches Sale Sail’s known/allowed prospect-domain policy and converts HTML parts/attachments before forwarding) and only appends requester public replies whose `In-Reply-To`/`References` match an existing notification. The standalone `mail-agent` profile `saleSailMail`/`mailProfile: "sale_sail"` handles Sale Sail mail leases.
- The Email log page (`#/admin/notifications`) shows masked outbox records; **Mail queues & agents** (`#/admin/mail`) manages tenant queue email addresses and shows agent heartbeats.

**Unsubscribe flow**

1. Customer emails link to `/#/unsubscribe?token=…`; opening the page only shows a confirmation card (GET never changes state).
2. Confirming sends `POST /api/privacy/unsubscribe` with the token (CSRF-protected for browser sessions).
3. On success, `notifyRequester` is set to `false` for that requester on that incident, an `email_unsubscribed` event is added to the public timeline, and further customer emails for the incident are suppressed. Calling it again is safe and reports `alreadyUnsubscribed: true`.

The token is `base64url(tenantId|ticketId)` followed by `.` and an HMAC-SHA256 signature using the application secret from `secrets.json`. It contains only internal IDs and no personal data.

**Privacy page, request centre and retention**

`/#/privacy` is a public trust-centre page with an actionable GDPR request centre: requester intake form (access, portability, erasure, rectification, restriction, objection, consent withdrawal, complaint/other), signed email verification and status links, and a privacy-officer staff queue with audit/governance controls. Privacy handlers (`app:tiny_tickets:privacy.manage`, tenant administrators or the `privacy_officer` role) can verify identity manually, manage statutory deadlines/extensions/clock stops, prepare/review/release short-lived JSON subject exports, run erasure previews with legal-hold override reasons and irreversible anonymisation across incidents, contacts, accounts, outbox, feedback and attachments, apply rectification/restriction/consent withdrawal and audit every action. Restriction flags suppress outbound notification composition. Policy defaults live in `config/itsm/privacy.json`; tenant files are `privacy_requests.json` and `privacy_restrictions.json`, included in export/clone (temporary export bundles stripped) and cascade purged. See [`docs/privacy-requests.md`](docs/privacy-requests.md). Tiny Tickets does not automatically purge incident history outside executed erasure requests; retention and deletion are operator-managed. Protect `outbox.json`, `privacy_requests.json`, `privacy_restrictions.json`, `secrets.json`, `tenant_directories.json` and mail-agent configuration files (credentials) accordingly; mail-agent logs may contain recipient/mail metadata.

## API reference

Base path: `/api`. Requests and responses are JSON. Browser authentication uses the PHP session cookie (`tiny_tickets_sid`; `HttpOnly`, `SameSite=Lax`, `Secure` over HTTPS); mutating requests (`POST`, `PATCH`, `PUT`, `DELETE`) require `X-CSRF-Token` matching the session token (returned by `/api/auth/session`, `/api/setup/status` and auth context responses). HTTP Basic/Apache Basic can establish the same session. Application/agent access uses `Authorization: Bearer tt_…`; bearer requests are tenant-bound, restricted by token type and do not require a CSRF token. Requests without valid credentials return `401`; failed CSRF returns `403 csrf_failed`.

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
| POST | `/api/setup/complete` | One-time wizard: creates tenant, first group, master local admin, app secret, optional LDAP/AD directory (`authBackend=ldap` + `ldap*` fields) and default mail queue; signs the admin in. |
| GET | `/api/auth/session` | `{initialized, authenticated, csrfToken}`. |
| POST | `/api/auth/login` | Email and password; session regenerated. Throttled. |
| POST | `/api/auth/logout` | Destroys the session. |
| GET | `/api/auth/context` | Current user (incl. scoped `assignments`), active tenant, permissions, accessible tenants (master only) and `meta` bundle. |
| POST | `/api/auth/switch-tenant` | Master administrator only; sets active tenant (not available to API tokens). |
| GET | `/api/meta/forms/{name}` | Form template JSON. Setup template is public only before setup; all others need a session. |
| GET | `/api/tickets` | Scoped, paginated list. Query: `offset`, `limit` (max 100), `sort`, `order`, `search`, `status`, `priority`, `category`, `groupId`, `assetId`, `assigneeId` (`me` allowed), `unassigned`, `majorIncident`. |
| POST | `/api/tickets` | Create incident (requires `app:tiny_tickets:tickets.create`). Derives priority, applies routing, starts SLA clocks, queues acknowledgement email. Staff may pass `assetIds` (CI ids) to relate services/software/servers; decommissioned CIs are rejected. |
| GET | `/api/tickets/dashboard` | Scoped statistics, recent incidents, SLA attention list and the caller's open incidents. |
| GET | `/api/tickets/{id}` | Full incident detail with visible comments, timeline, SLA state, allowed transitions and capability flags. |
| PATCH | `/api/tickets/{id}` | Partial update (requires `app:tiny_tickets:tickets.update`); optional `version` for optimistic concurrency; staff may change `assetIds` (existing links to decommissioned CIs may be kept, new ones are rejected). |
| POST | `/api/tickets/{id}/comments` | Add public reply or internal note (`app:tiny_tickets:tickets.commentInternal` required for internal). Staff public replies only email the customer when `viaEmail: true`; internal notes are never emailed. |
| GET | `/api/tickets/{id}/major-incident` | Major incident command panel: declaration, roles, status, stakeholder summary, visible updates, linked problems/changes/freezes/CIs/children, PIR link and permissions. |
| POST | `/api/tickets/{id}/major-incident/declare` | Declare major incident with optional command roles, major status, stakeholder summary and next update due (`app:tiny_tickets:major_incidents.manage`). |
| POST | `/api/tickets/{id}/major-incident/undeclare` | Remove major declaration and clear command metadata; derived priority recalculates. |
| PATCH | `/api/tickets/{id}/major-incident` | Update command roles, major status, stakeholder summary and next update due. |
| POST | `/api/tickets/{id}/major-incident/updates` | Post structured public/stakeholder/internal major incident update with title, body, channel and optional next update due. |
| POST | `/api/tickets/{id}/major-incident/children` | Link a same-tenant child/duplicate incident via `{ticketId}`. |
| DELETE | `/api/tickets/{id}/major-incident/children/{childId}` | Unlink a child/duplicate incident. |

### Work Plaza portal API (`/api/plaza`)

| Method | Path | Description |
| --- | --- | --- |
| GET | `/api/plaza/overview` | Portal name/tenant/user, permissions (including `canManageProducts`) and counts. |
| GET | `/api/plaza/categories` | Active data-managed catalogue categories (label, description, icon, colour, order) for the category-first landing page. |
| GET | `/api/plaza/catalogue` | Server-filtered and paginated eligible active visible offerings (`search`, `category`, `limit`, `offset`) with portal-safe fields/form schemas/pricing metadata `{items, total, limit, offset}`. |
| GET | `/api/plaza/catalogue/{id}` | Eligible offering detail. |
| GET | `/api/plaza/cis` | Minimal portal-safe CMDB CI labels for dynamic CI fields (`search`, `type`, `limit`, `offset`); requires `cmdb:reference`; active CIs only. |
| GET/POST | `/api/plaza/requests` | Own service requests; submit `{catalogueItemId, formData, productId?, productAction?}` with eligibility/form/CI validation, pricing/quantity snapshot and approval chain creation. |
| GET | `/api/plaza/requests/{id}` | Own request detail with safe timeline/form data and permissions. |
| POST | `/api/plaza/requests/{id}/action` | Own request `cancel`/`reopen`. |
| POST | `/api/plaza/requests/{id}/messages` | Own request follow-up message. |
| GET | `/api/plaza/incidents` | Own incidents with safe status/expected dates. |
| GET | `/api/plaza/incidents/{id}` | Own incident detail with public replies/events only and closure feedback link. |
| POST | `/api/plaza/incidents/{id}/replies` | Own incident public reply (automatically reopens Resolved/Closed incidents). |
| GET | `/api/plaza/approvals` | Manager approval inbox for pending `service_request` approvals assigned to the caller. |
| POST | `/api/plaza/approvals/{id}/decision` | Approve, reject (reason required) or delegate; synchronizes request status/event/outbox notification. |
| GET | `/api/plaza/products` | Own product/subscription inventory (or all tenant products with `scope=all` for `app:work_plaza:products.manage`), including pricing snapshots and removal-offering metadata. |
| POST | `/api/plaza/products/{id}/removal` | Submit a normal removal request against the offering's configured removal catalogue item for an own active product. |
| PATCH | `/api/plaza/products/{id}` | Product inventory manager correction (quantity/status/note) for ghost or stale entries. |
| GET | `/api/plaza/feedback` | Own closure feedback invitations/responses and tokenised public feedback links. |
| GET | `/api/plaza/help` | Published `end_user` self-help article summaries. |
| GET | `/api/plaza/help/{id}` | Published `end_user` self-help article body. |
| GET | `/api/changes` | Grouped change overview `{scope, ownedCiCount, current, upcoming, past, counts}`. Full for `app:tiny_tickets:changes.viewAll`; basic owner-limited projection otherwise. |
| POST | `/api/changes` | Create a draft change (`app:tiny_tickets:changes.manage`). Required: title, description, reason, type, risk, impact, category, plannedStart/End (UTC ISO), at least one affected `assetIds`, implementationPlan, rollbackPlan, testPlan. |
| GET | `/api/changes/calendar` | Calendar feed `{from, to, changes, windows, releases}` for UTC date range; includes active freeze/maintenance windows and release window markers with warnings. |
| GET/POST/PATCH/DELETE | `/api/change-templates`, `/api/change-templates/{id}` | List (`includeInactive=1`), create, update/version and deactivate change templates (`app:tiny_tickets:changes.manage`); `POST /api/changes` accepts `templateId` for prefill, snapshot and optional standard pre-approval. |
| GET/POST/PATCH/DELETE | `/api/change-calendar/windows`, `/api/change-calendar/windows/{id}` | List, create, update and delete freeze/maintenance windows (`app:tiny_tickets:changes.manage`). |
| GET/POST | `/api/releases` | Scoped release overview `{items, counts, summary}`; create a planned release (`app:tiny_tickets:changes.manage`). |
| GET/PATCH | `/api/releases/{id}` | Release detail (linked changes, window, go/no-go, collisions/freezes, readiness blockers, incidents, PIRs/actions, events, permissions); edit planned/ready releases. |
| POST | `/api/releases/{id}/ready` | Mark a planned release ready after linked changes are approved and all go/no-go checks are complete (`409 release_changes_not_approved`, `release_go_no_go_incomplete`). |
| POST | `/api/releases/{id}/start` | Re-check readiness plus release/change freeze conflicts and collisions (`409 release_freeze`, `release_collision`), start linked changes and move the release to `deploying`. |
| POST | `/api/releases/{id}/outcome` | Record `deployed`/`rolled_back`/`failed` with notes, rollback reason, verification result and linked incidents; synchronize linked changes. |
| POST | `/api/releases/{id}/cancel` | Cancel a planned/ready release with a reason. |
| GET | `/api/feedback` | Staff post-closure feedback list and CSAT summary (`app:tiny_tickets:improvement.view` or `app:tiny_tickets:tickets.viewAll`). |
| GET/POST | `/api/feedback/{token}` | Public tokenised feedback view/submission (one response, 30-day expiry; POST rejected in read-only mode). |
| GET/POST/PATCH | `/api/pirs`, `/api/pirs/{id}` | Post-incident reviews: list/view (`app:tiny_tickets:improvement.view`, `app:tiny_tickets:problems.viewAll` or `app:tiny_tickets:tickets.viewAll`), create/update (`app:tiny_tickets:improvement.manage`, `app:tiny_tickets:problems.manage` or `app:tiny_tickets:tickets.viewAll`). |
| GET/POST/PATCH/DELETE | `/api/improvement-actions`, `/api/improvement-actions/{id}` | Continual improvement register with summary counts, filters, owner/due date validation and delete. |
| GET/POST/PATCH | `/api/customers/organisations`, `/api/customers/organisations/{id}` | Customer organisations (`app:tiny_tickets:customers.view` read, `app:tiny_tickets:customers.manage` write). |
| GET/POST | `/api/views`, `/api/views/{id}`; `/api/views/{id}/results`; `/api/views/{id}/default` | Saved views CRUD, grouped cross-entity results and personal default selection; shared/private access enforced. |
| GET/POST | `/api/vulnerabilities`, `/api/vulnerabilities/import` | Imported vulnerability definitions/findings summary; import generic objects or `{provider:"nist_nvd",payload:…}` (`app:tiny_tickets:vulnerabilities.manage`: `app:tiny_tickets:security_manager`, tenant/incident/asset managers or master). |
| GET/POST/PATCH | `/api/customers/contacts`, `/api/customers/contacts/{id}` | Customer contacts with tenant contact lookup integration and LDAP/JIT linkage. |
| GET/POST/PATCH | `/api/customers/sites`, `/api/customers/sites/{id}` | Customer sites/locations. |
| GET/POST/PATCH | `/api/customers/contracts`, `/api/customers/contracts/{id}` | Contracts/entitlements with optional incident SLA overrides and covered CIs (`app:tiny_tickets:contracts.view`/`app:tiny_tickets:contracts.manage`). |
| GET | `/api/changes/{id}` | Full change detail incl. plans, approvals, collisions, events and permissions (`app:tiny_tickets:changes.viewAll`), or basic owner projection for approved/past changes affecting owned CIs; otherwise `404 change_not_found`. |
| PATCH | `/api/changes/{id}` | Edit a draft, submitted or rejected change (`app:tiny_tickets:changes.manage`); editing a rejected change returns it to draft. Past/approved/in-progress changes return `409 change_not_editable`. |
| POST | `/api/changes/{id}/submit` | Submit draft/rejected change for approval (`app:tiny_tickets:changes.manage`). |
| POST | `/api/changes/{id}/approve` | Approve a submitted change (`app:tiny_tickets:changes.approve`, not the creator, no collisions); optional `{note}` up to 500 chars. Returns `409 change_collision` with `details.collisions` when blocked. |
| POST | `/api/changes/{id}/reject` | Reject a submitted change (`app:tiny_tickets:changes.approve`, not the creator) with `{reason}` (3–500 chars). |
| POST | `/api/changes/{id}/start` | Move an approved change to `in_progress` (`app:tiny_tickets:changes.manage`); blocked with `409 change_collision` while collisions remain. |
| POST | `/api/changes/{id}/complete` | Record implementation outcome (`app:tiny_tickets:changes.manage`, status `in_progress`): `{outcome: "completed"|"failed", implementationNotes?}`. |
| POST | `/api/changes/{id}/cancel` | Cancel a draft/submitted/approved change (`app:tiny_tickets:changes.manage`) with `{reason}` (3–500 chars). |
| GET | `/api/assets` | List CIs with owner/group names, capability flags and linked incident counts (`app:tiny_tickets:assets.view` at tenant/queue/CI scope; owner/scoped CIs otherwise; `app:tiny_tickets:ci.updateAny` tokens see all). |
| POST | `/api/assets` | Register a service, software or server CI (`app:tiny_tickets:assets.manage` or `app:tiny_tickets:ci.register` token); allocates a per-tenant `CI-000001` number. |
| GET | `/api/assets/{id}` | CI detail plus `linkedIncidents` (resolved with the caller's incident scope) and `linkedTotal` (`app:tiny_tickets:assets.view`/`app:tiny_tickets:assets.manage` in scope, owner, or `app:tiny_tickets:ci.updateAny` token). |
| PATCH | `/api/assets/{id}` | Partial update of a non-decommissioned CI (`app:tiny_tickets:assets.manage` in scope or `app:tiny_tickets:ci.updateAny` token); changing type clears non-applicable fields. |
| POST | `/api/assets/{id}/decommission` | Retire a CI with `{reason}` (`app:tiny_tickets:assets.manage` in scope; discovery tokens cannot decommission); `409 asset_in_use` while open incidents are linked, `409 asset_decommissioned` for edits. |
| POST | `/api/assets/{id}/reactivate` | Return a decommissioned CI to `active` and clear the decommission record (`app:tiny_tickets:assets.manage` in scope). |
| GET | `/api/groups` | List tenant support groups (`app:tiny_tickets:tickets.update` or `core:admin.groups`). |
| POST | `/api/groups` | Create group (`core:admin.groups`). |
| PATCH | `/api/groups/{id}` | Update group (`core:admin.groups`). |
| DELETE | `/api/groups/{id}` | Deactivate group (`core:admin.groups`). |
| GET | `/api/users/lookup?search=…` | Active tenant contact lookup for requester autocomplete (staff/on-behalf permissions). |
| GET | `/api/users/{id}/contact` | Tenant contact card data for a user (job title, email, phone, location, groups, roles). |
| GET | `/api/users` | List tenant users (`core:admin.users`) with scoped assignments and token metadata (never hashes/passwords). |
| POST | `/api/users` | Create a tenant user (`core:admin.users`; assignments scoped tenant/queue/ci) or, when the core:master_administrator role is assigned by a global master, a global master account (`tenantId: null`, local interactive only). Supports `accountType: person|service`, `apiOnly`, `authSource: local|ldap`, `externalId`; all tenant accounts in an LDAP tenant must come from the directory. |
| PATCH | `/api/users/{id}` | Update user roles/assignments, groups, account type/api-only flag, profile/password (`core:admin.users`; privileged role changes master-only; self role/assignment changes forbidden; service/api-only accounts cannot set a password). |
| DELETE | `/api/users/{id}` | Deactivate user (`core:admin.users`). |
| GET | `/api/users/{id}/tokens` | List API token metadata for self or a managed user (`core:admin.users`). |
| POST | `/api/users/{id}/tokens` | Create token `{name, type}`: `full`, `mail_gateway`, `sale_sail_inbound`, `sale_sail_mail_gateway`, `ci_register`, `ci_register_update`; returns plaintext token once. |
| DELETE | `/api/users/{id}/tokens/{tokenId}` | Revoke an API token. |
| GET | `/api/routing-rules` | List tenant rules (`admin.routing`). |
| POST | `/api/routing-rules` | Create rule (`admin.routing`). |
| POST | `/api/routing-rules/test` | Preview matching rule for hypothetical values; mutates nothing (`admin.routing`). |
| PATCH | `/api/routing-rules/{id}` | Update rule (`admin.routing`). |
| DELETE | `/api/routing-rules/{id}` | Delete rule (`admin.routing`). |
| GET | `/api/tenants` | Master admin sees all tenants; a user with `core:admin.tenant` sees only their own. |
| POST | `/api/tenants` | Create tenant (master administrator only). |
| PATCH | `/api/tenants/{id}` | Update tenant (master administrator, or `core:admin.tenant` for own tenant). |
| POST | `/api/tenants/{id}/delete` | Permanently delete a tenant and cascade-purge all tenant data and blobs (`master administrator`, requires `confirmSlug`). |
| POST | `/api/tenants/demo` | Create the sample demo tenant (`master administrator`; one generated demo tenant at a time). |
| GET | `/api/tenants/{id}/export` | Export tenant bundle (`mode=blueprint|full`, `attachments=0|1`); master or own tenant admin; secrets excluded. |
| POST | `/api/tenants/{id}/import` | Merge-import bundle into a tenant (master only; `dryRun`, `includeUsers`, `includeTransactions`). |
| POST | `/api/tenants/clone` | Clone bundle into a new tenant with rollback on failure (master only; `name`, `slug`, `dryRun`, options). |
| GET/PUT | `/api/tenants/{id}/directory` | Read sanitized / save LDAP-AD connection (`PUT` master administrator only; bind password encrypted at rest). |
| PUT | `/api/tenants/{id}/directory/role-mappings` | Save AD/LDAP group → tenant role mappings (`roleMappings`); master administrators or the tenant's own administrators; privileged roles rejected. |
| POST | `/api/tenants/{id}/directory/test` | Test LDAP bind/search with supplied or saved config (`master administrator`). |
| POST | `/api/tenants/{id}/directory/sync-groups` | Refresh directory groups, profile fields and mapped roles for active LDAP/AD users; master or tenant administrators; records per-user sync timestamp/error. |
| GET | `/api/directory/users?search=…` | Search the tenant directory for provisioning (`master administrator` or `core:admin.users` when an enabled directory exists). |
| GET/POST/PATCH | `/api/mail-queues` / `/api/mail-queues/{id}` | Manage tenant mail queues with 1:1 mailbox email (`core:admin.mail`; list/create/update). |
| GET | `/api/mail-agents` | Agent heartbeat records for the active tenant (`core:admin.mail`/`core:admin.notifications`). |
| GET | `/api/agent/mail/queues` | Message-gateway view of tenant mail queues (`core:mail.agent` bearer token). |
| POST | `/api/agent/mail/lease` | Atomically lease queued messages for `{accountEmails, limit?, leaseSeconds?}` (`core:mail.agent`). |
| POST | `/api/agent/mail/messages/{id}/ack` | Mark leased message sent `{leaseToken, transport?}` (`core:mail.agent`). |
| POST | `/api/agent/mail/messages/{id}/fail` | Mark leased message failed `{leaseToken, error, transport?}` (`core:mail.agent`). |
| POST | `/api/agent/mail/bounce` | Report DSN bounce by `{messageId, recipient?, diagnostic?}`; marks matching outbox message failed (`core:mail.agent`). |
| POST | `/api/agent/mail/heartbeat` | Record agent heartbeat `{agentName, version?, accounts?, lastError?}` (`core:mail.agent`). |
| POST | `/api/agent/mail/inbound` | Skeleton inbound reply submission; only appends requester public replies matching notification Message-ID refs (`core:mail.agent`). |
| GET | `/api/notifications` | Outbox list with masked recipients; query `offset`, `limit`, `sort`, `order`, `search` (`core:admin.notifications`). |
| POST | `/api/notifications/{id}/retry` | Requeue a non-sent outbox message (`queued`) for agent delivery (`core:admin.notifications`). |
| GET/POST/PATCH/DELETE | `/api/categories` / `/api/categories/{id}` | Tenant custom categories per object type; base catalogue immutable (`admin.categories`). |
| GET/POST/PATCH/DELETE | `/api/lists` / `/api/lists/{listKey}/{id}` | Tenant option lists (asset locations, service hours, availability targets, vendors, operating systems, environments, service catalogue); base entries immutable (`admin.categories`). |
| GET/POST | `/api/attachments` | List attachments for an accessible `entityType`/`entityId`; multipart upload with `file`, `entityType`, `entityId`, optional `description`. |
| GET | `/api/attachments/{id}/download` | Authenticated, integrity-checked attachment download with safe attachment headers. |
| DELETE | `/api/attachments/{id}` | Delete an attachment (uploader or parent-record manager). |
| GET/PATCH | `/api/sla-levels` / `/api/sla-levels/{id}` | Tenant SLA matrix by criticality/environment; list read, edit `admin.sla`. |
| GET/POST/PATCH/DELETE | `/api/sla-calendars`, `/api/sla-calendars/{id}` | List, create, update and delete tenant SLA business calendars with working intervals, timezone, holidays and group/CI/contract assignments (`data.manage` / `data.approve` for writes). |
| GET/PATCH | `/api/sla-policy` | Read/update tenant SLA policy (pause statuses, service-request and change target maps, near-breach percent) (`data.manage` / `data.approve` for writes). |
| GET | `/api/sla-alerts` | Idempotent near-breach/breach escalation alert log and counts (`data.manage`, `data.approve` or `reports.view`). |
| GET/POST | `/api/problems` | Grouped problem overview (`open`, `knownErrors`, `past`, `counts`) / create problem. |
| GET/PATCH | `/api/problems/{id}` | Problem detail/edit (`app:tiny_tickets:problems.manage`). |
| POST | `/api/problems/{id}/transition` | Problem action: `investigate`, `known_error` (workaround required), `resolve` (rootCause + resolutionNotes), `close` (`app:tiny_tickets:problems.close`), `reopen`, `cancel`. |
| GET/POST | `/api/service-requests` | Scoped service request list/catalogue / create request. |
| GET | `/api/service-requests/{id}` | Service request detail and timeline. |
| POST | `/api/service-requests/{id}/action` | `approve`/`reject` (`app:tiny_tickets:service_requests.approve`), `start`, `fulfill`, `cancel`, `reopen`. |
| GET/POST | `/api/knowledge` | Knowledge overview/search/filter (`audience=internal|end_user`) / create draft article (defaults to internal audience). |
| GET/PATCH | `/api/knowledge/{id}` | Article detail/update (manage permissions). |
| POST | `/api/knowledge/{id}/action` | `submit_review`, `publish` (`app:tiny_tickets:knowledge.publish`), `archive`/`reopen` (`app:tiny_tickets:knowledge.archive`). |
| GET | `/api/reports/service-owner` | Owner report: owned CIs/services, CMDB health, SLO current-vs-last-year trends, KCS gaps and backlog. |
| GET | `/api/changes/calendar?from=YYYY-MM-DD&to=YYYY-MM-DD` | Nearby changes for change calendar/day view (`app:tiny_tickets:changes.viewAll`). |
| POST | `/api/privacy/unsubscribe` | Public (session + CSRF still required); body `{token}`; withdraws email updates for the incident. |
| GET | `/api/privacy/request-options` | Public privacy request policy, contacts and request types for `tenant=<slug>`. |
| POST | `/api/privacy/requests` | Public privacy request intake (honeypot + rate limiting); generic acknowledgement and signed email link. |
| GET | `/api/privacy/requests/status` | Signed-token requester status (redacted, no personal data before verification). |
| POST | `/api/privacy/requests/verify` | Verify requester email with signed token. |
| GET | `/api/privacy/requests/export` | Signed short-lived requester export download. |
| GET/PATCH | `/api/privacy/requests`, `/api/privacy/requests/{id}` | Privacy handler queue/detail and lifecycle actions (`privacy.manage`). |
| POST | `/api/privacy/requests/{id}/verify` | Manual identity verification by a privacy handler. |
| POST/GET | `/api/privacy/requests/{id}/export` | Prepare/review or download a subject export bundle for staff review. |
| POST | `/api/privacy/requests/{id}/erasure/preview` | Preview erasure scope and linked legal holds. |
| POST | `/api/privacy/requests/{id}/erasure/execute` | Confirmed erasure/anonymisation with mandatory override reason when legal holds apply. |

Successful creates return `201`. Setup must be complete before authenticated endpoints; common error codes include `setup_required` (428), `validation_failed` (422), `invalid_credentials` / `unauthorized` / `invalid_basic_credentials` / `basic_credentials_missing` (401), `forbidden` / `cannot_approve_own_change` (403), `csrf_failed` (403), `login_throttled` (429), `version_conflict` (409), `already_sent` (409), `ticket_cancelled` (409), `asset_in_use` / `asset_decommissioned` / `already_decommissioned` / `asset_not_decommissioned` / `lease_mismatch` (409), `change_collision` / `change_not_editable` / `change_not_submittable` / `change_not_pending_approval` / `change_not_approved` / `change_not_in_progress` / `change_not_cancellable` (409), `ticket_not_found` / `asset_not_found` / `change_not_found` / `mail_queue_not_found` / `message_not_found` / `directory_not_configured` (404/409 as applicable) and `server_error` (500).

## Product and role model

The product definition is maintained as a machine-readable model in [`docs/product/application-model.json`](docs/product/application-model.json) with [`application-model.schema.json`](docs/product/application-model.schema.json) and [`docs/product/design-guide.md`](docs/product/design-guide.md). It describes **components and contract versions, role-serving capabilities, views, role/view fit (0–4), organization roles (service manager, service operations manager, product owner, product area owner, portfolio manager, strategic product manager, people manager/team lead), gaps and decisions**. `bin/product-model` renders it for humans (`--role=...`, `--matrix`, `--gaps`, `--decisions`). See [`docs/product/design-guide.md`](docs/product/design-guide.md).

## Storage capabilities and migration

The active storage backend advertises explicit limits through `StorageCapabilitiesDTO` (`GET /api/health` → `data.storage` and `/api/auth/context` → `storage`): driver, tenant-scoped tree, archive partitions, transactions, multi-writer safety, full-text history search and materialized read models. JSON is the dependency-free default for small/demo/test deployments; SQL/PDO (SQLite, PostgreSQL) is the planned scale path behind the same repository contracts. Repository contract scenarios live in `tests/storage_contract.php`. See [`docs/storage.md`](docs/storage.md) for the data tree, capability boundary, offline migration and SQL/search/job roadmap.

## Testing

```sh
# Domain/API test suite (dependency-free PHP)
php tests/run.php

# Browser DOM/UI test suite (jsdom + real Bootstrap bundle)
npm install
npm run test:dom

# Both
npm run test:all
```

The PHP suite is dependency-free and runs against a temporary data directory, so it never modifies `data/`. It currently contains 152 tests covering:

- Setup validation, first-run initialisation, `secrets.json` hashing/permissions, setup lock-out.
- Users, roles, master-admin safeguards, password policy, duplicate email rejection, `passwordHash` omission from API output.
- Support groups, routing rule validation/order, routing preview (no cursor mutation), round-robin, least-load (via `group_default`) and queue routing, and major-incident P1.
- Ticket creation, derived priority and SLA targets, workflow enforcement, requester/agent/manager visibility scopes (including agents retaining access to incidents they reported), filtering, search and pagination.
- Internal notes vs public replies, email content privacy (no internal or resolution notes), on-hold pause, priority changes while on hold (no double-counted pause), reopen extension, requester reply auto-reopen, SLA recalculation, version conflicts.
- Unsubscribe suppression and timeline visibility.
- Multi-tenant isolation and tenant context switching, dashboard scoping, outbox masking and retry rules, input helper normalisation.
- Asset management: CI numbering, service/software/server fields, validation (asset tag uniqueness, IP, dates, licence counts, forbidden direct `decommissioned` status), type-change field cleanup, incident linking/filtering and requester restrictions, staff-only CI audit events, decommission blocking with open incidents, required reason, read-only decommissioned state, historical links, reactivation, asset permissions, owner-scoped CI access (My CIs) and tenant isolation.
- Authentication providers: Basic auth against local password hashes/LDAP, credential fingerprints, Apache `REMOTE_USER` matching and password re-verification, missing forwarded password rejection, inactive users, no re-challenge on rejected Basic credentials, session precedence, pre-setup/session-endpoint lockout protection, and the provider-to-session/CSRF flow.
- Multi-role users and change management: scoped assignments (tenant/queue/CI), tenant-admin restrictions on privileged roles, change validation (plans, schedule order, CI existence/decommissioned CIs), change roles and scopes, full overview/detail vs owner-basic projection (only approved/past changes and only owned CIs), approval by `app:tiny_tickets:change_manager`, creator self-approval rejection, rejection/edit-to-draft/resubmit, cancellation, start/complete/fail, collision detection (`overlap` and `in_progress`) blocking approval and start until resolved, Current/Upcoming/Past buckets, and tenant isolation.
- Subdirectory installs: base-path stripping for request routing (whole-segment matching), root vs prefixed base paths, and auto-detected email base URLs including the prefix.
- Tokens and directory: Bearer API token auth, token types/abilities/revocation, SHA-256 token hash storage and omission from API output, `ci_register` vs `ci_register_update` asset permissions, `core:admin.auth` permission split for per-tenant directory config, connection test and LDAP/local backend switching with tenant-admin conversion, AES-GCM encryption of bind passwords, LDAP user provisioning rules, setup wizard LDAP directory persistence and default mail queue.
- Mail agent/message gateway: queue rendering and no-reply payloads, customer acknowledgement + staff new-incident/update notifications, customer `viaEmail` opt-in replies, atomic leases/no double-lease, ack/fail/requeue, timeline delivery/failure markers, DSN bounce matching by Message-ID, skeleton inbound reference/sender matching, filter plugin accept/drop/replace protocol, MIME and DSN parser helpers, and local queue updates. (SMTP/IMAP socket clients are pure PHP; tests cover protocol helpers/config flow rather than live mail servers.)
- CI discovery: context/default merging and full CI JSON definitions overriding defaults; example nmap plugin is syntax-checked and documented.
- Problems, service requests, knowledge/KCS, SLA matrix, owner reporting, advanced DCIM CMDB validation/dependencies/compliance/custom fields, category management, and change calendar feed. Knowledge coverage includes lifecycle, audience validation/filtering and Work Plaza end-user help isolation; Scope Crepe coverage includes per-project hourly rates, forecast calculation, persisted delivery history/snapshots, bounded project forecast series, sprint burndown with ideal/capacity/scope markers, velocity/trend/variance, completion-range and unit-aware cost projections, derived fallback, permissions/tenant isolation, history transfer/clone remapping/cascade deletion, demo chart fixtures and clone preservation.
- Tenant data management option lists: base immutability, custom entries, asset/SLA/catalogue validation, custom environment SLA matrix seeding and custom availability targets.
- Attachments: all six workspace entity types, tenant/entity authorization, requester upload vs delete rules, path/filename sanitisation, allow-list/MIME/magic-byte rejection of active/spoofed content, empty/binary text checks, tenant isolation and SHA-256 tamper detection.
- Read-only demo mode: mutating API calls rejected with `read_only` while reads/login work and the JSON store refuses direct mutation.
- Demo dataset: tenant-as-customer plus external customer organisations/contacts/sites/contracts, contract SLA overrides on seeded incidents, CI/SR customer links, 9 ordered routing rules covering all conditions/modes/strategies, CSAT feedback responses/pending invitations, PIRs and improvement actions with overdue/completed states, and complete cascade deletion of customer/routing/continual-improvement data.
- Views: shared/private access, multi-entity sections with support-group filters and presets, shared/personal default precedence, tenant isolation and deletion.
- Vulnerabilities: NIST NVD provider parsing CPEs/version ranges, generic object import, live CI matching (OS/software/database properties, version exclusions), service-owner report dependency closure findings and tenant isolation.
- Demo tenant lifecycle: adding a separate demo tenant to an existing installation, demo credentials and tenant isolation, duplicate-demo protection, active/last-tenant/confirmation safeguards on deletion, and cascade purge of tenant records, users, counters and attachment blobs.
- Archiving: yearly archive files for old terminal records, active-search exclusion, include/only scopes, archived detail resolution/read-only conflicts, and report history inclusion.
- Change templates and calendar: template version snapshots, placeholder prefill, next UTC window, standard-only pre-approval, pre-approval blocking inside a freeze, global vs CI-specific freeze conflicts on submit/approve/start, and maintenance window CRUD/calendar range.
- Releases and deployment: validation/scoping, go/no-go and unapproved-change readiness gates, ready/start transitions, freeze/collision 409 codes, outcome/rollback/verification/linked incidents with audit events, linked change completion/failure, PIR/improvement source linking, release KPIs, calendar markers, transfer/clone remapping and cascade deletion; demo verification releases.
- Server-side list tables: Changes, Problems, Releases and Service Requests accept `table=1` with `search`, `sort`, `order`, `limit`/`offset` and tab/bucket filters through shared `TableQuery`; legacy non-table overview shapes and counts/catalog/summary data are preserved, and table queries cover search, sorting, buckets and pagination.
- Sale Sail CRM app: manifest/module/API-prefix gating and app-contributed `adminSections`, permissions and sales/mail roles, campaign CRUD/call scripts, preparation checklist fields/gating and stage probabilities, next actions/auto-suggestions, templates, attempts/do-not-call, reminders/follow-up calendar, win/loss reasons, common CRM CSV normalisation/owner fallback, isolated prospect records and duplicate/delete guards, priced offer history/validation/cascade/tenant isolation, Tiny Tickets-disabled degradation, lead transfer/Won-opportunity conversion with customer/contact/draft contract + onboarding, provider grants/actor boundaries, plain-text mail threads/drafts/send/lease/ack/fail/retry, protected mail attachments, MIME `text/plain` generation, HTML-to-text/MIME parsing, known-prospect-domain colleague/thread routing and allowed/ignored/duplicate policies, currency-grouped reports, owner-scoped cold-calling queue/search/callbacks/wait state, CSV/JSON/vCard import, full export/clone remapping/attachment entity remapping/cascade deletion, DOM rendering and demo fixtures; offer price history and CRUD on lead/opportunity workspaces, plus layout regressions for app grant wrapping, mail-setting account badges and tenant heading context.
- Work Plaza category-first catalogue and data-managed categories, `cmdb:reference` minimal CI projection and `ci-select`/`ci-multiselect` field validation/snapshots, token/currency recurring pricing and subscription metadata, fulfilment hook registry and Work Plaza product inventory, removal request flow/ghost tolerance, offering-owner scoping and product-manager corrections, plus full-bundle transfer/cascade deletion of product inventory.
- Unified SLA calendars/policies/clocks/alerts: business-hours DST/weekend/holiday math, assignment precedence, 24/7 compatibility, policy validation and maps, contract→CI matrix→priority precedence, configurable incident/request/change pause statuses with history/events, service-request and change clocks, idempotent near-breach/breach alert log and outbox pointers, KPI/profile metrics, tenant transfer/clone remapping and cascade deletion; demo calendar/policy fixture.
- Continual improvement: closure email feedback link, anonymous feedback submission once/expiry/validation, tenant-wide CSAT summary, per-service CSAT in the service-owner report (linked-incident scoping, owned-scope summary), automatic major-incident PIR drafts, PIR lifecycle/publication, improvement action owners/due dates/overdue transitions/deletion and permissions; demo seeding populates CSAT responses/pending invitations, PIRs and improvement actions.
- Tenant transfer: blueprint vs full export, secret stripping, attachment content export/verification, integrity tamper rejection, clone dry-run/remapping/counters, foreign-email user skipping, portable import with stripped master roles/unusable imported passwords, merge idempotency for configuration, and authorization checks.
- Customers and LDAP: customer organisation/contact/site/contract CRUD/validation/permissions/tenant isolation, including data-list validation for support hours/availability targets and custom tenant list entries; ticket/service-request/CI/change/problem links; automatic contract selection and SLA override persistence; LDAP tree-scope JIT user/contact/organisation provisioning on login and agent action; AD group→role mapping reconciliation with manual role preservation; privileged-role rejection; tenant-admin mapping management; directory search suggestions without import; customer data transfer/clone/cascade deletion.
- Contacts and filters: user phone/location fields, tenant contact lookup permissions, incident requester contact fields, and opened-by/authored-by filters across workspaces.
- Storage generation 2: tenant-scoped JSON data tree, explicit capability metadata and legacy-layout detection, offline generation-1 → generation-2 migration (dry-run, checksums, split counters/archives/globals, permissions, in-place cutover, force/refusal, empty-folder detection), lock-free snapshot reads on read-only directories, and the backend-neutral repository contract suite (tickets pagination/filtering/isolation, sequences, round-robin, outbox leases, views/actions/attachments CRUD and persistence).
- Application model: machine-readable role/component/capability/view/gap/decision model validates internally, covers all seven organization roles and matches the configured system-role catalogue.
- Operations dashboard: cross-service metrics (majors, SLA breaches, unassigned), risk/workload/service health aggregation, priority incident flags/links, ticket visibility and tenant isolation; DOM rendering.
- Service profiles: service-centric profile/read model composition (ownership, SLA/contracts, dependencies, CSAT, vulnerabilities, CMDB risks, PIRs/improvement actions, backlog/recent), visibility/scoping/404 isolation and consistency with the service-owner report; DOM list/profile rendering.
- Platform shell, namespaced roles and Administration: unified app manifest catalogue (`config/plugins.json`) with Tiny Tickets/Scope Crepe/Doc Drawer as equally toggleable apps, module/API ownership declarations, rail with enabled apps and admin-only Setup sprocket (all-apps-disabled fallback), central API-prefix and module-metadata gating (`plugin_disabled`), Setup sidebar/routes, shared kernel administration (users, Teams & groups, tenant/directory, mail accounts/delivery agents, outbox/email log) accessible in Setup shell even when TT is disabled and not duplicated in the TT sidebar, Tiny Tickets-owned routing/support-queue/notification-settings modules split out, auth handler summary with directory config/test/backend switching (`core:admin.auth`), admin-triggered directory group refresh for existing LDAP users with last-sync timestamps and error reporting, manifest cards with exposed/requested scopes, app toggles, personal main-app preference in the user menu with persistence/fallback/meta, project/drawer sidebar root switchers, redundant footer/self-overview link cleanup, contextual 403/404 pages (current app brand/sidebar, hydrated fallback navigation, single main-app link; bad project/drawer URLs render clear not-found pages instead of leaving the plugin sidebar loading) and DOM interactions. Cross-app capability grants enforce requested/exposed scopes with default/explicit tenant consent, admin checkbox saving, `app_grant_missing`, audit log rendering, export/delete/migration coverage and Work Plaza API-consumer client boundary isolation (no direct Tiny Tickets services in the Work Plaza facade). Delegated app token exchange provides short-lived audience/scope/actor-bound `ttapp_` tokens; `/api/tiny-tickets/v1/portal/...` provider HTTP endpoints enforce app tokens/grants/actor rules; `HttpWorkPlazaApiClient` + `StreamHttpTransport` exercise the full portal contract over a transport boundary with tamper/expiry/subset/cross-app tests. Service-principal client credentials bound to API-only service accounts support JSON/Basic token exchange, scope subsets, current-grant enforcement, rotation/revocation with immediate outstanding-token invalidation, secret-once handling, audit and admin UI create/rotate/revoke flows.
- Central mail accounts and Tiny Tickets notification bindings: MailQueueDTO account capabilities/default, unique default enforcement, `/api/mail-accounts` aliases, Mail account/agent/outbox UI terminology, Teams & groups kernel form split, TT Support queues routing/mail-account/inbound modal, TT Notification settings default/per-queue account bindings, NotificationService per-queue → app default → account default resolution, validation/permissions and demo-safe fallbacks.
- Shared tasks/checklists and approval chains: task status/checklist/assignment/completion audit, single/all/any/ordered approval chains, reject reasons, delegation/cancellation/expiry, self-approval prevention, parent access through incident/change/problem/service-request/PIR services, workflow UI modals and demo verification fixtures; tenant transfer/clone/delete wiring.
- SQLite storage backend and migration: config-selected PDO SQLite driver, dedicated relational tables/indexes, schema migrations, immediate transactions, sequence/outbox persistence, read-only enforcement, offline JSON->SQLite dry-run/apply with read-back checksum verification and unsafe-overwrite refusal, plus legacy-layout refusal; document upload modal lists allowed types/size and OpenDocument ODT/ODS/ODP uploads are accepted and validated.
- Privacy request centre (GDPR data-subject requests): public `#/privacy` intake for access/portability/erasure/rectification/restriction/objection/consent withdrawal/complaint/other with honeypot and rate limiting, generic acknowledgement, signed HMAC status/verification/export links, redacted requester status view, privacy officer role (`app:tiny_tickets:privacy.manage`) staff queue with due/overdue indicators and lifecycle transitions, deadline extensions and clock stop/resume, internal/requester audit visibility, server-side subject export bundles with optional internal notes and short-lived signed downloads, erasure preview + confirmed anonymisation with legal-hold override reasons across incidents, service requests, contacts, accounts, outbox, feedback and attachments, rectification before/after audit, restriction email suppression, consent withdrawal, tenant export/clone/deletion handling and demo fixtures.
- Doc Drawer documentation plugin: tenant-configurable enablement and metadata gating, tenant-public vs restricted drawers, drawer-scoped role assignments/validation, folders/pages/files tree, immutable Markdown revisions with attachment manifest hashes, revision diff/content preservation, PNG/PDF/text/Office upload validation and content-addressed download integrity, file version immutability, inline image references in revisions, PHP upload limit metadata and node archive behavior; approval workflow (draft/in-review/approved/published, hidden drafts for readers, withdrawal/rejection, admin self-approval audit, restricted drawer-admin approval), drawer access ACLs for users, support groups and matched AD/LDAP directory groups, folder/page node ACL inheritance with restrict-only allowlists and explicit break-inheritance, effective access previews with restricted-drawer admin coverage warnings, ACL/inheritance audit events, node ACL transfer/clone remapping, Markdown-first page templates (built-in service overview/runbook, maintenance summary/change record and project status report scaffolds plus tenant custom templates with manager CRUD, New document template selection and placeholder rendering into immutable initial revisions, transfer/clone/delete lifecycle and verification fixtures), full-bundle tenant transfer/clone/import of drawers, trees, immutable revisions, file versions, content-addressed blobs, ACLs, workflow actors and drawer-scoped role assignments with Markdown/file reference remapping, graceful missing-principal/blob degradation and deletion coverage, and page/inline review comments (threaded replies, resolve/reopen permissions, quoted-text anchors with orphan detection, side-panel UI, transfer/deletion wiring and verification fixture). Built-in Scope Crepe connector embeds (`scope_crepe.project_items` with project/sprint/type/status/assignee/search filters and `scope_crepe.backlog` with filters plus bounded ordering) render caller-permission-scoped project tables through the same snapshot/live connector framework, top-level `projectId` embed config, Bootstrap Table UI and editor insert dialog; unauthorized projects are rejected through WorkItemService/ProjectAccessService, snapshot payloads freeze in revision/manifest hashes and built-in calls are audited. External Doc Drawer connectors (Jira, generic HTTP/JSON and sanitized HTML) are admin-managed with AES-256-GCM encrypted write-only credentials, HTTPS/SSRF/header/param/path guards, bounded proxy timeouts/response caps and per-connector rate limits; `:::connector{connector,operation,params,mode,title}` embeds render JSON as escaped Bootstrap Tables and HTML in a sandboxed iframe, with snapshot mode freezing normalized payload in immutable revision/manifest hashes and live mode showing a Live data badge via a page-ACL-checked proxy; the admin Connectors modal manages create/edit/test/delete/audit, tenant transfer strips credentials and remaps connector ids, and demo fixtures include an inactive sample connector. Offline draw.io diagram embeds support `.drawio` upload/versioning with size/XML/visible-cell validation, `:::drawio{fileId,caption,height}` blocks, dependency-free PHP rendering of uncompressed or compressed draw.io XML to sanitized inline SVG, page/file previews with clear missing/corrupt/malformed errors, Print/PDF SVG output, editor insert modal, revision attachment hash pinning, transfer/clone `fileId` remapping and demo fixtures (in-browser editing remains deferred). Signed PDF snapshot manifests pin approved/published revision source hashes, attachment hashes, workflow events and optional browser-generated PDF SHA-256 hashes; approval audit signatures (signer identity/role/time/self-approval) are explicitly distinguished from optional detached Web Crypto ES256 cryptographic signatures, with verification/tamper detection, signature/manifest revocation with reasons, JSON+PDF audit bundle export, offline `bin/verify-drawer-manifest` CLI, UI cards/modals, tenant export/clone remapping (hash recomputation and safe signature degradation) and demo PDF/crypto fixtures.
- Scope Crepe project delivery plugin: tenant-configurable enablement and metadata gating, project-scoped role assignments (including `app:scope_crepe:project_product_owner`, invalid project scope rejection and removal of broad `projects.*` grants), scoped project/work-item/sprint access, Kanban WIP limits selected from known work item statuses with validated whole-number limits and unknown-status rejection, private live standup notes with team-decided order/current-speaker/timer privacy, methodology-driven ceremony definitions and persisted sessions (planning state/votes/decisions/work-item refinement, retrospective checklist/notes, Waterfall phase gate), immutable ceremony record artifacts with definition snapshots, read-only locking, history/start-new-session semantics, action items with work-item promotion, project-overview and sprint-review record links, one-way incident/problem project/work-item pointers, per-project hourly rate and cost currency configurable at creation/edit (GBP/EUR/USD/CNY-RMB/JPY and more, empty falls back to installation default) with currency-aware cost forecasts/charts/sprint costs/PRINCE2 tolerances and forecast fallback, persisted delivery history events and bounded project/sprint daily snapshots, `GET /api/projects/{id}/forecast-series` and `GET /api/sprints/{id}/burndown` bounded chart APIs, velocity/trend/variance and remaining-sprint forecasts, completion-range confidence and target comparison, unit-aware cost projection series, derived fallback for legacy projects, dependency-free SVG charts with accessible table fallbacks and insufficient-history states, transfer/clone event/snapshot remapping, cascade deletion, pointer/role/hourly-rate/currency preservation, project-local Access ACLs for users, support groups and AD/LDAP directory groups with effective access preview, manager coverage warnings, project-scoped enforcement without global role overreach and directory-group matching after sync, project-local roadmap plus portfolio roadmap filters (project, methodology, project status, epic status), explicit cross-project blocked-by/depends-on work-item dependencies with cycle/access validation, dependency view/blocked flags, clone id remapping and delete cleanup, portfolio delivery reporting rollup (`GET /api/projects/report`) with progress/points/hours, forecast vs completed cost grouped by project currency, ceremony/decision/action and PRINCE2 summaries, linked incident/problem risks and blockers, print plus JSON/CSV export UI, and demo seeding with completed/active sprint history and cross-project dependency fixtures.

The DOM suite (`tests/dom/ui.test.mjs` + `tests/dom/features.test.mjs` + `tests/dom/projects.test.mjs` + `tests/dom/doc-drawer.test.mjs` + `tests/dom/privacy.test.mjs` + `tests/dom/workflow.test.mjs` + `tests/dom/platform.test.mjs` + `tests/dom/mail-support.test.mjs` + `tests/dom/administration-workspace.test.mjs` + `tests/dom/major-incident.test.mjs` + `tests/dom/login.test.mjs` + `tests/dom/work-plaza.test.mjs` + `tests/dom/sale-sail.test.mjs` + `tests/dom/releases.test.mjs` + `tests/dom/sla.test.mjs` + `tests/dom/lists.test.mjs`, **146 tests**) runs the real page/component ES modules in jsdom with the bundled jQuery, Bootstrap JS and Bootstrap Table and stubs only the data-source boundary. It covers:
- `FormRenderer`: required validation, select option resolution, preserving legacy select values, conditional visibility, free-form and option-backed key-value rows (including numeric value validation and duplicate-key rejection), repeatable list rows and serialization.
- modal lifecycle: form submit/close and hash-link navigation closing the modal first.
- regression: knowledge cards open article modals with attachments; service request cards open detail dialogs.
- attachments panel: escaped filenames/descriptions, upload refresh, empty-file validation.
- requester autocomplete: debounce lookup, suggestion selection filling name/email/job title/phone/location.
- contact links: contact card modal with mailto/tel/contact fields.
- DCIM: country → location → room cascade, explicit rack-unit grid rows, drag-over visual state, confirmation popup before update, visual move to the new rack/U, unracked-device pool, creating a new CI directly in an empty slot (prefilled rack/U), and placing an existing/unracked CI from another location into a slot with confirmation.
- Change templates/calendar: template picker in New change applying prefilled fields/placeholders/next UTC window/freeze hint and submitting `templateId`; templates page edit modal; month calendar grid with freeze/maintenance windows and window creation modal.
- Releases/deployment: module routes/nav and list page create modal; detail go/no-go toggles, edit modal, mark ready, start deployment, outcome recording with linked incident selection, warning blockers, draft PIR and improvement action creation; calendar release markers and release-window warnings.
- SLA calendars/policy/detail clocks: SLA & calendars page rendering; calendar create/edit modal with intervals/holidays/assignments payload conversion; policy edit nested-map conversion; ticket/service-request/change detail SLA basis, calendar and pause-history display.
- Continual improvement: CSAT/PIR/register rendering, overdue highlighting, editing an improvement action, and creating a PIR from resolved/closed incidents populated in the modal select.
- Public feedback: client-side score validation, score/resolved/comment/consent submission, thank-you and already-submitted states, and expired-link error state.
- Tenant transfer: export button download call, clone modal pasted-JSON validation, dry-run preview, and confirmed clone execution/result summary.
- Customers and directory mappings: Customers page tabs/data rendering, organisation create modal, contact edit modal, SLA contract display, contract support-hours/availability-target selects populated from data-management meta; Tenants page AD group → role mapping modal with add/save flow.
- Views, CSAT and vulnerability report: Views page default loading, grouped section results, sidebar switching and personal default pinning; service report NIST NVD findings table with CVE links, severity/CVSS, matched product/version and per-service vulnerability summary, plus owned-scope and per-service customer satisfaction.
- Stacked list tables: Changes and Problems server-side bootstrap-table tabs/buckets, stacked details and whole-row click navigation; Releases whole-row open with inline Edit action; Service Requests whole-row click dialog trigger; Services list and all four Customers tabs use stacked bootstrap-tables; Reports owned-services, NIST NVD findings, CMDB health and backlog bootstrap-tables; KPI scalar metric tables.
- Sale Sail CRM app: manifest/module/sidebar and overview stat/pipeline/recent rendering with New lead modal and Import vCard; lead list status/reminder filters/search with attention badges, detail button-only Prep assistant modals, campaign call script/override/materials/info-package mailto, watchlist and personal company/contact notes, next-action scheduling/suggestions, quick/template activities and do-not-call state, activity completion, transfer modal submission and converted/onboarding state; cold-calling top search (digits/name/company/non-due contacts), CTI `tel:` links, Previous/Next, condensed contact/company/interest context, call outcomes with next-action capture, upcoming 7-day list with open/reschedule, test-call-table loader, quick/custom callback scheduling, automatic wait state and CSV/JSON/vCard import modal; pipeline list/detail create/edit/delete and checklist, priced offer history/create/edit/delete on lead and opportunity workspaces, mark Won/Lost reason modal and Won-opportunity conversion panel/onboarding tasks; isolated companies/contacts CRUD/delete confirmation and Import vCard; activities list/complete/log; 7-day follow-up calendar; overview attention reminders; Tiny Tickets customer tables with prefilled New lead from org/contact and grant error; reports with win/loss reasons and permission errors.
- Work Plaza category-first entry/category-only initial load, server category/search catalogue requests, dynamic CI picker filtering/submission, My products pricing display and removal request form, and product-manager inventory reconciliation.
- Module registries and per-domain configuration: backend module registry/duplicate rejection, form auto-discovery/programmatic registration, config fragment merging/duplicate detection, and option metadata for new module roles. Architecture: [`docs/architecture-modules.md`](docs/architecture-modules.md).
- User directory providers and service accounts: local/LDAP provider selection, tenant namespace enforcement (LDAP tenants require directory-sourced tenant accounts and verify entry existence, including for service accounts), global master accounts live above tenants with `tenantId: null`, passwordless service accounts with API-key-only hard switch rejecting form/Basic/session auth, bearer token auth for service accounts, service accounts usable as assignees/group members/CI owners when their roles qualify, tenant-admin directory provisioning, and global-master isolation/safeguards.
- Privacy request centre: public form options/submission with generic acknowledgement, signed status/verification/download view, staff queue and detail modal, export prepare/release metadata, erasure preview confirmation/legal-hold override, and audit history rendering.
- Doc Drawer plugin: module routes and dataSource methods, home drawer portfolio + primary New document action, new document/folder modals, drawer space tree, rendered page with heading/children indexes and image URL, approval workflow buttons/notices/approval modal, WYSIWYG editor route with revision save (and in-review lock/restricted flag), revision history line diff, drawer access ACL modal for users/support groups/AD groups with effective access preview/warnings/audit history, node access modal for restrict-only allowlists/inheritance/effective preview, signed snapshot manifest card (distinct audit/crypto signature labels, PDF/bundle links, verify/create/sign/attach/revoke modals with real WebCrypto P-256 signing), external and built-in Scope Crepe connector snapshot/live embed hydration (Bootstrap Tables, sandboxed HTML iframe, Live/Snapshot badges, errors, fenced examples), admin Connectors manager create/test/audit flows, editor insert-connector modal including built-in top-level project filter config, draw.io embed page SVG hydration/caption/download/height and missing/corrupt/malformed error states, draw.io file preview/error, editor insert-diagram modal, upload modal allowed types/OpenDocument/draw.io/size limit, file metadata/preview/version list, and administration directory group refresh action/error reporting.
- Demo verification fixtures: the demo tenant seeds a standing Scope Crepe `VER` Feature verification project covering all work item types/statuses/priorities, two earlier completed sprints plus planned/active sprints, persisted project/sprint delivery history snapshots exercising burn-up, velocity, projections, cost series, burndown ideal/capacity lines and scope-change/blocked markers, the PRINCE2 v7 governance overlay fixture (roles, tolerances/escalation, PID/business case/highlight products, registers, approved stage gate and pending exception decision), standup session and ceremony records, plus a restricted Doc Drawer `VER` verification drawer covering all approval workflow revision states, restricted content, user/group/AD-directory-group ACL entries, inherited and break-inheritance node ACL fixtures, a published signed snapshot manifest with attached PDF, approval audit signatures and a verified ES256 cryptographic signature, an uploaded `.drawio` verification diagram embedded in a published offline-SVG page, a published Scope Crepe built-in connector embed page with frozen `VER` project-items snapshot, an inactive `Example Jira (inactive sample)` external connector fixture without credentials, versioned files and inline image attachments; the Scope Crepe `VER`/`NSP` projects also seed resolved and unresolved cross-project dependencies for the portfolio roadmap and delivery report.
- Scope Crepe project plugin: Option B slim app rail with swapped context sidebar (Tiny Tickets nav hidden while in the plugin, project tree in the sidebar, mobile drawer beside the rail), work-item breadcrumbs, topbar Scope Crepe brand resolution only when enabled, portfolio/overview/backlog/board/planning/roadmap/work-item pages, project-overview delivery insight SVG charts (burn-up, velocity, cost projection) with accessible `details` table fallbacks and range/interval re-query controls, insufficient-history project state, PRINCE2 governance sidebar/tree link and workspace page (tailoring/principles, role cards, tolerance escalation cards, process ceremony links, bootstrap-table products/registers, decision cards and product/register/decision modals), project Access modal (ACL entries for users/groups/directory groups, effective preview, coverage warnings, add/remove entries), portfolio roadmap filters/dependency table/blocked rows and delivery report currency-grouped summary/print/export actions, work-item dependency display and edit selection, Doc Drawer template selection/manager and page comment side panel (threads, inline orphaned anchors, resolve/reopen and comment/reply modals), sprint-review burndown chart with ideal/capacity lines/scope-change markers/table fallback/range controls/empty state, live standup private prep notes/team-decided order/current-speaker focus/timer, ceremony panel steps/votes/checklists/decision log/action items/work-item refinement, read-only ceremony records page with filters and export controls, and scoped project permissions in route guards.

## Extending

- **Architecture overview:** see [`docs/architecture-modules.md`](docs/architecture-modules.md) for the module vision, shared registries (backend `ModuleRegistry`, `FormRegistry`, frontend module descriptors) and how to add a module/form/config fragment.
- **Add a form template:** add `config/forms/<name>.json` — `FormRegistry` auto-discovers it and `GET /api/meta/forms/<name>` serves it immediately; no allow-list edit is needed. Field types supported by the renderer include `text`, `email`, `password`, `number`, `color`, `tel`, `url`, `date`, `datetime-local`, `textarea`, `select`, `checkbox`, `checkbox-group`, `role-assignments`, `key-value` (name/value lines serialized as an object; set `keyOptionsSource` or `keyOptions` to render the key as a select, and `valueType: "number"` with optional `valueMin`/`valueMax` for numeric limits), `list` (repeatable row list with per-item subfields serialized as an array) and `computed`. Sections whose fields are all hidden by `visibleIf` are hidden automatically (used by the asset form for type-specific sections).
- **Add a status, priority, category, channel, impact, urgency, resolution code, role or permission:** edit the owning fragment in `config/itsm/` (`incidents.json`, `roles.json`, `permissions.json`, …). Workflow transitions live under `workflow` in `incidents.json`; SLA targets and matrix under `priorities`/`priorityMatrix` (`incidents.json`) and `slm.json`. If you add a workflow status, add it to `statuses` (and `activeStatuses` if it counts as open). Code reads these definitions dynamically.
- **Add or change a CI type, lifecycle status, criticality, environment, compliance status or licence type:** edit `config/itsm/assets.json`. Type-specific form fields are declared in `config/forms/asset.json`, cleaned up in `AssetService::cleanAndValidate()` and validated/rendered dynamically from the metadata bundle. DCIM/room/rack option metadata is contributed by `AssetModule`.
- **Add or customise a tenant-managed option list:** base lists live in `config/itsm/lists.json` (`optionLists`), plus the shared environments (`config/itsm/assets.json`) and service catalogue (`config/itsm/service_requests.json`). Data administrators add/relabel/deactivate tenant entries through **Data management → Option lists** (`/api/lists`). Add a new list by adding an `optionLists` entry, exposing it in `CategoryModule::contributeMeta()` and pointing a form field's `optionsSource` at it.
- **Onboard newcomers with a demo tenant:** use the setup-wizard checkbox, **Tenants → Add demo tenant**, or `php bin/seed-demo --tenant`; remove it from **Tenants** with the trash action (cascade-deletes all tenant data). See [`docs/demo.md`](docs/demo.md).
- **Lock a demo deployment read-only:** set `TINY_TICKETS_READ_ONLY=1`; mutating API calls return 403 `read_only`, while login, listing and downloads work without writing auth metadata. Combine with read-only data-directory permissions (`chmod`) after seeding for defence in depth; see [`docs/demo.md`](docs/demo.md).
- **Add or change attachment rules:** edit `config/itsm/attachments.json` (`attachments.allowed` MIME/extension specs and per-entity size/count limits). See [`docs/attachments.md`](docs/attachments.md) for the security model.
- **Archive policy:** run `php bin/archive-records --days=90` from cron; retention is controlled by `--days` and the terminal timestamp/year fields documented in [`docs/archiving.md`](docs/archiving.md).
- **Background jobs:** run `php bin/job-worker --once --limit=20 --lease=60 --json` from cron/systemd, or enqueue core jobs with `php bin/job-worker --enqueue=sla_check --tenant=<slug> --payload='{"dryRun":true}'`; inspect with `--inspect`/`--dry-run`. See [`docs/jobs.md`](docs/jobs.md).
- **Add a routing strategy:** add its definition to `routingStrategies` in `config/itsm/routing.json`, then implement the assignment branch in `RoutingEngine::route()` (`src/Routing/RoutingEngine.php`). Rules store their own strategy. A rule with `strategy: "group_default"` resolves to the target group's `routingStrategy` (configured on the group form); any other rule strategy overrides the group default for that rule. Update the `least_load`/`round_robin`-style member selection and the groups' default options as needed.
- **Add or change a change type, risk, impact, category or status:** edit `config/itsm/changes.json`. Statuses carry a `group` (`current`, `upcoming`, `past`) used by the overview; the workflow rules themselves are enforced in `ChangeService` (see `approve()`, `start()`, `complete()`, `cancel()`), so update those methods when adding new transitions.
- **Add an authentication provider (SSO/OIDC/SAML):** implement `TinyTickets\Auth\AuthProviderInterface` (`name()`, `credentialsFingerprint(Request)`, `authenticate(Request): ?UserDTO`). Return/provision a `secrets.json` `UserDTO` so roles, tenants, scoped assignments, sessions and CSRF continue to work. Register the provider in `App::makeAuthManager()`; no controller or UI changes are needed. Per-tenant LDAP/AD is already built in via `DirectoryService`/`LdapClient`.
- **Add an email trigger/template:** extend `NotificationService::queue()`/`compose()` in `src/Services/NotificationService.php` and update/add templates in `src/Mail/templates/`. Core only renders/queues; mail transport and filters live in `src/MailAgent/` / `bin/mail-agent`.
- **Add a mail filter plugin:** configure a per-account `filters` command in the agent JSON; the executable receives the JSON envelope on stdin and returns `{action, reason?, message?}` — see [`docs/mail-agent.md`](docs/mail-agent.md).
- **Add a CI discovery plugin:** implement any executable receiving the context JSON on stdin and emitting full CI JSON definitions on stdout (see `plugins/nmap_discover.py` and [`docs/ci-discovery.md`](docs/ci-discovery.md)).
- **Add a page/route or navigation entry:** add the page under `public/assets/js/pages/`, then add a lazy route and/or nav entry to the owning subsystem descriptor in `public/assets/js/modules/<module>.js` (registered in `public/assets/js/modules/index.js`). `app.js` and `navigation.js` consume the registry; no central route list edit is needed.

Known limitations:

- English-only interface and email templates.
- Business calendars support weekly intervals, holidays and IANA timezones; advanced multi-team OLA/SLA underpinning contracts and custom per-priority/change-type policy engines beyond the tenant maps remain follow-up design work.
- JSON files are suitable for small teams. Every JSON mutation rewrites a whole tenant document under a lock; SQLite/PDO is available (`TINY_TICKETS_STORAGE=sqlite`), while PostgreSQL clustering, scoped full-text search and scheduled report delivery remain backlog items (durable background jobs/leased worker, bounded reporting read models/KPI reports and offline snapshots are implemented; see [`docs/jobs.md`](docs/jobs.md), [`docs/reporting.md`](docs/reporting.md) and [`docs/storage.md`](docs/storage.md)).
- Core has no direct SMTP/IMAP transports and no background retry worker; mail delivery requires a configured `bin/mail-agent` process. No automatic data retention purge and no self-service password reset. Inbound email ticket creation/parsing is intentionally only the not-recommended skeleton; provider extensions (aliases, custom mail backends) live in agents/plugins.
- LDAP/AD integration supports one directory connection per tenant using simple bind + subtree search over LDAPS/StartTLS (no SASL/Kerberos/OAuth or live group-sync daemon; users/service accounts are provisioned explicitly from directory entries and verified present). Apache/AD group mapping is not automatic. Service accounts in LDAP tenants are linked to a directory entry for identity provenance but authenticate at runtime with local Tiny Tickets API tokens, not LDAP binds.
- **Backlog:** LDAP-tenant configuration area to map AD/LDAP groups to roles and automatically create users discovered in a configured directory tree/subtree; KB feedback/KCS quality metrics; report exports; cable/patch-panel DCIM and capacity heatmaps.
- API tokens are per-user with a fixed set of token types (`full`, `mail_gateway`, `sale_sail_inbound`, `sale_sail_mail_gateway`, `ci_register`, `ci_register_update`); there is no OAuth/OIDC authorization server.
- Asset/DCIM management does not yet cover contract/cost workflows, cable/patch-panel management or capacity heatmaps; custom fields cover simple extra attributes, and protected attachments are available on CI records. The demo seeder is for sandbox/demo use only (weak `demo@northwind.example / demo` credentials). Decommission history is cleared on reactivation. The example nmap plugin requires nmap and appropriate privileges.
- Change management is intentionally lightweight: one approving change manager (four-eyes) rather than a multi-member CAB workflow with voting/delegation; releases group changes with go/no-go checks and deployment outcomes, while environment/pipeline automation and monitoring connectors remain future integrations; collision checks consider shared affected CIs and planned windows (not staff availability, maintenance calendars or CI dependencies). Decommissioning an asset does not yet check for linked upcoming changes. Backlog: SLA alerts to queue owners.
- Single-process PHP built-in server is for development; use Apache/Nginx with PHP-FPM for real deployments.

## ITIL modules, reporting and DCIM

Problem management, service requests, KCS knowledge, tenant SLA levels, service-owner reporting, advanced CMDB/DCIM, tenant category management and the change calendar are documented in [`docs/itsm-modules.md`](docs/itsm-modules.md). Problem management is now implemented (the earlier forward-looking design is retained in [`docs/problem-management-next-release.md`](docs/problem-management-next-release.md) for historical context).

## Security notes

- **Local assets only.** All JavaScript, CSS, fonts and icons are bundled under `public/assets/vendor`. The Content-Security-Policy sent by `public/index.php` restricts scripts, connections, fonts and frames to the same origin (`style-src` also allows inline styles); there are no third-party requests. The app also sends `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy` and `Cache-Control: no-store` on API responses.
- **Sessions.** The session cookie is `HttpOnly`, `SameSite=Lax`, `Secure` when HTTPS is detected (including via `X-Forwarded-Proto`), uses strict mode and cookie-only sessions, and the session ID and CSRF token are regenerated at authentication. The session stores only user id, active tenant id, CSRF token and (for request-based providers) the provider name plus a non-secret credential fingerprint; the user is reloaded from `secrets.json` on every request so deactivation and role changes apply immediately.
- **CSRF.** Every browser-session `POST`, `PATCH`, `PUT` and `DELETE` request requires `X-CSRF-Token` matching the session token, checked with `hash_equals`. This applies to Basic-authenticated sessions too; a non-browser Basic client must first obtain a session cookie and CSRF token from `/api/auth/session` or `/api/auth/context`. Bearer API tokens are not ambient cookies, are hashed at rest and therefore do not require CSRF.
- **Basic / Apache authentication.** HTTP Basic credentials are verified via `CredentialVerifier` against the same user backend as login (local password hash in `secrets.json` or tenant LDAP bind); there is no second password store. When Apache sends `REMOTE_USER`, the Basic password must still be forwarded and verified, and the Basic username must equal `REMOTE_USER`. Always use HTTPS; set `TINY_TICKETS_AUTH_BASIC=0` to disable Basic auth when it is not used. Logout cannot revoke browser-cached Basic credentials — that is controlled by the browser/Apache session.
- **Directory secrets and mail agent.** LDAP bind passwords are encrypted at rest in `tenant_directories.json` with AES-256-GCM derived from the application secret and are never returned by the API. Mail agent SMTP/IMAP credentials exist only in the agent configuration file (protect with `0600`); keep TLS verification enabled. Agents authenticate with a scoped, revocable `core:message_gateway` bearer token.
- **Login throttling.** After 5 failed attempts within 15 minutes for the same IP + email pair, authentication is blocked for 15 minutes (`login_throttled`, HTTP 429). Both the login form and Basic auth provider share the throttle. Buckets are stored hashed in `data/rate_limits.json`; success clears the bucket.
- **Optimistic concurrency.** `PATCH /api/tickets/{id}` checks `version` when supplied and returns `409 version_conflict` if another update won.
- **Secrets.** `passwordHash` is never included in API responses by any transformer. Passwords are **hashed** with `password_hash()` (not encrypted). The `appSecret` is stored as plaintext in `secrets.json` and protected by file permissions (`0600`) and by keeping `data/` outside the web root. `secrets.json` and the rest of `data/` (including `tenant_directories.json`, `mail_queues.json`, `outbox.json` and `mail_agents.json`) are never served by the web server. API token hashes and password hashes are never returned by transformers.
- **Production basics.** Serve over HTTPS, set `TINY_TICKETS_URL` (including any subdirectory prefix) so email links use the correct public URL, keep `TINY_TICKETS_DEBUG=false`, point the web root (or alias) at `public/`, and make sure `data/` is writable only by the PHP process user. Note that link detection falls back to the `Host` header if `TINY_TICKETS_URL` is unset.

## License

Tiny Tickets is free software: you can redistribute it and/or modify it under the terms of the **GNU General Public License, version 3 only** (GPL-3.0-only), as published by the Free Software Foundation.

This program is distributed in the hope that it will be useful, but **without any warranty**; without even the implied warranty of merchantability or fitness for a particular purpose. See the `LICENSE` file for the full licence text, or <https://www.gnu.org/licenses/gpl-3.0.html>.

Copyright (C) 2026 Tiny Tickets contributors.
