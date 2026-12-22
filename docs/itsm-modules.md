# ITIL modules: problems, service requests, knowledge, SLM, reporting, advanced CMDB/DCIM

This release adds the next layer of ITIL process objects on top of incidents, changes and the CMDB.

## Problem management
- Data: `problems.json`, references `PRB-000001` per tenant.
- Lifecycle: `identified → investigating → known_error → resolved → closed`, plus `reopened` and `cancelled`.
- Fields: statement, description, category (tenant-extensible), priority, owner, support group, affected CIs/services, linked incidents, linked changes, symptoms, workaround, root cause, resolution notes and timeline events.
- Roles: `problem_manager` (manage + close), `problem_coordinator` (manage) and `problem_user` (view/create); tenant administrators and incident managers also get view/manage permissions.
- APIs: `GET/POST /api/problems`, `GET/PATCH /api/problems/{id}`, `POST /api/problems/{id}/transition`.
- UI: `#/problems`, `#/problems/:id`.

## Service requests
- Data: `service_requests.json`, references `SR-000001` per tenant; versioned catalogue items in `service_catalog_items.json` extend the legacy `serviceCatalog` option list (see [`service-catalogue.md`](service-catalogue.md)).
- Lifecycle: `new → approved/rejected`; `new|approved → in_progress → fulfilled`; cancellable/reopenable where applicable.
- Queue ownership: every request is bound to an owning support queue (`supportGroupId`). Catalogue requests inherit the catalogue item's required owning queue; legacy requests use the selected queue or default to the tenant's Service Desk queue. Starting a request auto-assigns a queue agent when appropriate; explicit assignees must belong to the owning queue.
- Requester is captured from the signed-in user (or on-behalf fields for staff with `service_requests.createOnBehalf`); related CIs and fulfilment/decision notes are supported.
- Roles: `support_agent` works queue/assigned requests and incidents; `service_request_coordinator` is queue-scoped (`service_requests.viewGroup`) rather than tenant-wide; `service_request_manager` has tenant-wide visibility (`viewAll`), approval and management; `service_requester` has `viewOwn` only and sees just its own submissions. Lists expose queue/assignee columns and a support-queue filter for staff.
- APIs: `GET/POST /api/service-requests`, `GET /api/service-requests/{id}`, `POST /api/service-requests/{id}/action`.
- UI: `#/service-requests`.

## Major incident command and communications
- Incident fields: `majorIncidentDeclaredAt/By`, `incidentCommanderId`, `commsLeadId`, `scribeId`, `stakeholderSummary`, `nextUpdateDueAt`, `majorStatus` (`declared`/`monitoring`/`resolving`/`resolved`) and `duplicateOfTicketId`; existing `majorIncident` priority/SLA behavior remains compatible.
- Structured updates live in `major_incident_updates.json` (`MajorIncidentUpdateDTO`): title, body, visibility (`public`/`stakeholder`/`internal`), channel (`portal`/`email`/`phone`/`status_page`/`other`), next update due, author and timestamp.
- Permission `app:tiny_tickets:major_incidents.manage` (tenant administrator, incident manager, incident coordinator) controls declaration, roles, command details and child links; assigned command roles can post updates. Internal updates require `tickets.commentInternal` and are excluded from requester panels and outbox email; public/stakeholder updates queue `major_incident_update` outbox mail respecting requester preferences.
- APIs: `GET/PATCH /api/tickets/{id}/major-incident`, `POST /api/tickets/{id}/major-incident/declare`, `POST /api/tickets/{id}/major-incident/undeclare`, `POST /api/tickets/{id}/major-incident/updates`, `POST /api/tickets/{id}/major-incident/children`, `DELETE /api/tickets/{id}/major-incident/children/{childId}`.
- UI: Major incident command panel on incident detail with declare/edit/undeclare, role summary, update feed/composer, related problems/known errors/changes/freeze context/CIs, child/duplicate incidents and PIR link; dashboard open major incidents list. See [`major-incidents.md`](major-incidents.md).

## Knowledge management (KCS)
- Data: `knowledge.json`, references `KB-000001` per tenant.
- Lifecycle: `draft → in_review → published → archived` (reopen archived to draft), with tags, category, linked service/CIs and audience (`internal` — default, agents only — or `end_user`).
- Visibility/audience: only published `end_user` articles are exposed in Work Plaza Help (`/api/plaza/help`, `/api/plaza/help/{id}`). Published `internal` articles remain in the staff KCS workspace, and Work Plaza returns `404 work_plaza_help_not_found` for internal/draft/in-review/archived articles. Existing records without an audience default safely to `internal`.
- Roles: `knowledge_manager` (publish/archive/manage), `knowledge_coordinator` (manage), `knowledge_user` (create/view all), and internal service-desk roles with `knowledge.viewPublished`; the KCS workspace is internal only — `service_requester` has no knowledge/KCS permissions or nav entry. Authors can see their drafts.
- APIs: `GET/POST /api/knowledge` (supports `search`, `status`, `category`, `assetIds`, `mine`, `audience`), `GET/PATCH /api/knowledge/{id}`, `POST /api/knowledge/{id}/action`.
- UI: `#/knowledge` list cards and article modals show audience badges, and the list includes an audience filter (`Agents only` / `End user (Work Plaza Help)`). The knowledge form defaults to `Internal — agents only`.

## Service level management and SLO reporting
- One SLA matrix per tenant, spread by **CI business criticality × environment** (`slaBaseMinutes` and `slaEnvironmentFactors` in `config/itsm/*.json`), stored in `sla_levels.json` and seeded lazily (4 criticalities × 5 environments by default).
- Response/resolution targets and optional availability targets are editable per level by `core:data.manage`/legacy `app:tiny_tickets:data.manage` (Data Administrator/Data Manager), tenant administrator or master, through the data approval workflow.
- `GET /api/sla-levels`, `PATCH /api/sla-levels/{id}`; UI `#/data?tab=sla` (Data management tab). Direct SLA calendar and policy configuration writes are recorded in the data-management change log (`auditOnly` resources in the shared DataAdminRegistry).
- Service-owner reporting endpoint `GET /api/reports/service-owner` and UI `#/reports`:
  - **Owned stuff**: all CIs where `ownerId` is the signed-in user, with owned services highlighted.
  - **CMDB health**: CI refresh/revalidation due (≤90 days), end-of-support/EOL, vendor support end, compliance flag expiry and non-compliant status.
  - **SLO statistics/trends**: per owned service, current year vs last year incident totals, resolved counts, response/resolution SLO compliance %, and nearby backlog counts.
  - **KCS coverage**: published articles linked to each service; services without published coverage are listed as gaps.
  - **Backlog**: all open incidents, active changes, open problems and open service requests affecting owned services (deduplicated), plus CI risk dates. Backlog rows are clickable links to the normal incident/change/problem views or the service-request dialog (`#/service-requests?open=…`).

## Advanced CMDB, dependencies and DCIM
- Added CI types: `room`, `rack`, `network`, `switch`, `database`, `application` beside `service`, `software`, `server`.
- New CI fields: `category`, `country` (rooms; managed country list), `refreshDate`, `vendorSupportEndDate`, `complianceStatus`, `complianceExpiry`, `lastVerifiedAt`, `customFields` (JSON object), `dependsOnIds` (CI dependencies), `networkId`, `networkInterfaces` (JSON array with switch/port links).
- DCIM fields and validation: rooms (`rackCapacity`), racks (`roomId`, `rackCapacityU`), servers/switches (`rackId`, `heightU`, `rackPositionU`, `powerDrawWatts`, switch `portCount`). Rack capacity, slot overlap, room rack capacity, network/switch references and dependency existence are validated server-side.
- UI: Assets & CIs form supports the new types/fields; `#/dcim` provides cascading country → location → room filters (plus plain object search), an accurately positioned rack-unit grid (one explicit grid row per U), and drag/drop moving of servers/switches between empty rack slots with a confirmation popup, server-side capacity/overlap validation and visual move highlighting. The DCIM view uses the normal CI visibility scope: tenant asset viewers see the whole register; scoped/owner-only roles see permitted CIs.

## Shared core Data administration (option lists and resources)
- Data management is a **core platform capability**, not a Tiny Tickets-owned screen. `DataAdminRegistry` collects descriptors contributed by modules/plugins implementing `DataAdminContributorInterface::contributeDataAdmin(App)`. Each contribution can provide:
  - **Option lists:** `label`, `description`, immutable `base` entries and optional `actions` (`create`/`update`/`deactivate`), `fields` (`label`/`description`/`icon`/`color`/`sortOrder`/`active`), and `managePermissions`/`viewPermissions`/`approvePermissions`. `DataListService` reads and enforces these descriptors (generic CRUD at `/api/lists`); unsupported actions return `403 forbidden`, undeclared fields are ignored, and base IDs remain immutable.
  - **Data-admin resources:** a label/description, an `actions` map of action name → `{method, path}` endpoints, optional `pathPrefixes`/`excludePaths`, `area`/`areaPrefixes` for change-log grouping, `route` for UI linking, `approval` (maker-checker) or `auditOnly` (audited direct write), and `submitPermissions`/`managePermissions`/`viewPermissions`/`approvePermissions`. The registry drives `GET /api/data-admin/catalog` (plus `meta.dataAdmin`), maker-checker staging/auditing (`App::maybeStageDataChange`, `DataAuditService`), action matching/captured IDs, and summary labels in `DataChangeService::describe()`.
- `DataAdminModule` is a core module (not listed in any app's `moduleIds`/API prefixes) and owns `/api/data-admin/catalog`, `/api/lists`, `/api/data-changes` and `/api/data-management-log`, so contributed features survive when the Tiny Tickets app is disabled. Core permissions `core:data.manage` and `core:data.approve` are granted to `app:tiny_tickets:data_admin`/`app:tiny_tickets:data_manager` (and `core:data.manage` to tenant administrators) alongside the legacy `app:tiny_tickets:data.*` permissions; descriptors can require any app-specific permission instead.
- The Data management UI (`#/data`) is a core route and exposes **Data resources** (registered resources, groups/kinds, actions, approval mode and links) plus the existing Categories/Option lists/SLA levels/Service catalogue/Approvals/Change log tabs for Tiny Tickets contributors. Data-management users also reach it from the universal user menu; Tiny Tickets keeps its Data sidebar entries when enabled. Option-list create/edit/deactivate buttons follow each list descriptor's `allowedActions`.
- Built-in Tiny Tickets resources currently contributed: `categories`, `sla_levels` (approval), `sla_calendars`/`sla_policy` (audited direct-write), `customers` with organisation/contact/site/contract areas, `routing_rules` (excluding `/api/routing-rules/test`), `support_queues`, `groups`, `service_catalog` (catalogue managers may submit), and core `lists`. Built-in option lists: `asset_locations`, `service_hours`, `availability_targets`, `asset_vendors`, `asset_operating_systems`, `asset_countries`, `service_catalog_categories`, `environments` and `service_catalog`. New built-ins/plugins add their own contributions without editing core Data management.
- `app:tiny_tickets:data_admin` submits data-management changes and `app:tiny_tickets:data_manager` approves/rejects them (tenant administrators also submit; master admin can approve/bypass). Every submission, decision and direct approver mutation for a contributed resource is appended to `data_management_log.json` and visible to data-management users in **Data management → Change log** (`GET /api/data-management-log`).
- **Categories:** base categories from `config/itsm/*.json` are always included and immutable; tenants add/edit/deactivate custom categories per object type (`incident`, `change`, `asset`, `problem`, `service_request`, `knowledge`) in `tenant_categories.json`. APIs: `GET /api/categories?objectType=…`, `POST /api/categories`, `PATCH/DELETE /api/categories/{id}`.
- **Option lists:** tenant-managed lists replace formerly free-text or config-only dropdowns:
  - `asset_locations` (asset location), `service_hours` (asset service hours), `availability_targets` (asset availability target **and** SLA level availability target), `asset_vendors` (CI vendor/manufacturer), `asset_operating_systems` (CI operating system), `environments` (shared environment list + SLA matrix), `service_catalog` (service request catalogue items). Base defaults stay deliberately small: `asset_locations` only ships **HQ Office** and **Remote / home**, and `asset_operating_systems` only ships **Linux (other)**; tenant administrators add their actual offices/data centres/cloud regions and deployed OS products/versions as tenant entries. The demo seeder creates tenant entries for the demo fixtures it uses.
  - **Upgrading from the earlier larger shared base lists:** earlier releases shipped extra shared bases such as `London DC1`, `London DC2`, `Manchester DC2`, `Frankfurt DC`, `Cloud / EU-West`, `Cloud / UK-South`, `Windows Server 2025`, `Windows Server 2022`, `Windows Server 2019`, `Ubuntu 24.04 LTS`, `Ubuntu 22.04 LTS`, `RHEL 9`, `VMware ESXi 8` and `Cisco IOS-XE`. Existing assets keep stored values without runtime conversion/readers. Run offline `php bin/migrate-ci-option-lists --dry-run` then `php bin/migrate-ci-option-lists` while the app is stopped: it scans asset records and creates tenant-managed `asset_locations` / `asset_operating_systems` entries whose exact stored `id` and `label` match each referenced value not already in the current base list or an existing tenant entry. Assets are not rewritten, existing tenant entries (including inactive ones) are preserved, and repeated runs are idempotent. The script targets the generation-2 JSON tree by default and supports an existing SQLite database with `--sqlite=FILE`; see [`storage.md`](storage.md) for the complete upgrade order.
  - Base entries live in `config/itsm/lists.json`, `config/itsm/assets.json` (environments) and `config/itsm/service_requests.json` (serviceCatalog) and are immutable. Tenant entries live in `tenant_value_lists.json`.
  - Existing records keep stored values if an entry is deactivated; forms show the old value as an "(existing value)" option so edits never silently clear data. Adding a custom environment automatically extends the tenant SLA matrix for that environment. Custom availability targets are validated across service CIs and SLA levels.
  - APIs: `GET /api/lists?listKey=…`, `POST /api/lists`, `PATCH/DELETE /api/lists/{listKey}/{id}` (core `DataAdminModule`). UI: `#/data` (**Data management**, Data resources + Categories/Option lists tabs, plus SLA levels, Service catalogue, Approvals and Change log for permitted roles).
- Forms use the managed values as selects and the backend validates them for create/new values (legacy unchanged values remain editable).
- Custom fields and network interfaces are rendered as add/remove rows (name/value lines for custom fields, structured rows for interfaces with switch selector) rather than raw JSON textareas; the detail modal shows them as readable name/value lines and tables.

## Change calendar day view
- `GET /api/changes/calendar?from=YYYY-MM-DD&to=YYYY-MM-DD` returns in-scope changes overlapping a UTC date range with summary/collision data.
- The change creation page shows an eight-day strip around the planned start, with nearby changes and a warning when a change shares selected affected CIs.

## Backlog / next ideas
- Problem/SR/KB ↔ incident two-way detail cards and automated problem creation from recurring incidents.
- LDAP group-to-role mapping + auto-provisioning of users discovered in a directory tree (tracked in README/roles docs).
- SLA alerts to queue owners; change blackout calendars; KB feedback/KCS article quality metrics; reporting exports/CSV; full DCIM cable/patch panel management and capacity heatmaps; service request approval chains and catalogue item forms.


## Contacts, requester autofill and opened-by views

- Users have job title, phone and location contact fields. LDAP/AD directory mappings include configurable `titleAttribute`, `phoneAttribute` and `locationAttribute` (defaults `title`, `telephoneNumber`, `physicalDeliveryOfficeName`).
- Tenant contact lookup (`GET /api/users/lookup?search=…`) powers requester autocomplete on the incident create form and service-request dialog for staff with on-behalf rights. Selecting a suggestion fills name, email, job title, phone and location; ticket/service-request records store requester job title, phone and location.
- User names in detail views/timelines with a user id open a contact card (`GET /api/users/{id}/contact`): job title, email link, phone link, location, roles, support groups, identity source and active status. CI chips/links open the CI detail; problem linked incidents/changes open their normal pages; report backlog/KCS/service/health links open their records.
- Workspaces include **Opened by me** filters (tickets, changes, problems, service requests) and **Authored by me** for knowledge. Requester incident views are simplified: status/search plus their own incidents only.

## Lifecycle archiving

Closed history grows without bound in any ITSM. `bin/archive-records` moves terminal incidents, changes, problems and service requests older than N days into `data/tenants/<tenantId>/archive/<year>/<type>.json` (partitioned by terminal year per tenant). Active lists exclude archived records; details remain resolvable by id but read-only; incidents expose `archived=hide|include|only`; reports include archived incidents for prior-year SLO trends. See [`docs/archiving.md`](archiving.md).
