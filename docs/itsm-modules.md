# ITIL modules: problems, service requests, knowledge, SLM, reporting, advanced CMDB/DCIM

This release adds the next layer of ITIL process objects on top of incidents, changes and the CMDB.

## Problem management
- Data: `problems.json`, references `PRB-000001` per tenant.
- Lifecycle: `identified -> investigating -> known_error -> resolved -> closed`, plus `reopened` and `cancelled`.
- Fields: statement, description, category (tenant-extensible), priority, owner, support group, affected CIs/services, linked incidents, linked changes, symptoms, workaround, root cause, resolution notes and timeline events.
- Roles: `problem_manager` (manage + close), `problem_coordinator` (manage) and `problem_user` (view/create); tenant administrators and incident managers also get view/manage permissions.
- APIs: `GET/POST /api/problems`, `GET/PATCH /api/problems/{id}`, `POST /api/problems/{id}/transition`.
- UI: `#/problems`, `#/problems/:id`.

## Service requests
- Data: `service_requests.json`, references `SR-000001` per tenant; versioned catalogue items in `service_catalog_items.json` extend the legacy `serviceCatalog` option list (see [`service-catalogue.md`](service-catalogue.md)).
- Lifecycle: `new -> approved/rejected`; `new|approved -> in_progress -> fulfilled`; cancellable/reopenable where applicable.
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
- Data: `knowledge.json` (articles with owner, review cadence/due/last-reviewed fields and attached CI links; references `KB-000001` per tenant), `knowledge_feedback.json` (helpfulness votes/comments with user or public token hash) and `knowledge_versions.json` (immutable content snapshots). These files are tenant-scoped, included in export/clone as documented in [`knowledge-quality.md`](knowledge-quality.md), and cascade-deleted with the tenant.
- Lifecycle/quality loop: `draft -> in_review -> published -> archived` (reopen archived to draft), with tags, category, linked service/CIs, audience (`internal` - default, agents only - or `end_user`), article owner, review cadence and review due dates. Published articles can be marked reviewed; overdue/due-soon states, helpfulness percentages/counts and version history are surfaced on cards/modals and in reporting. Editing/publishing/restoring captures version snapshots and restoring an older version creates a new draft. Helpful/not-helpful feedback with optional comment is one vote per user (or per signed public token) and is exposed on articles and KPI reports.
- Visibility/audience: only published `end_user` articles are exposed in Work Plaza Help (`/api/plaza/help`, `/api/plaza/help/{id}`). Published `internal` articles remain in the staff KCS workspace, and Work Plaza returns `404 work_plaza_help_not_found` for internal/draft/in-review/archived articles. Existing records without an audience default safely to `internal`. Public feedback links/tokens are exposed only for published `end_user` articles.
- Roles: `knowledge_manager` (publish/archive/manage/view versions/restore), `knowledge_coordinator` (manage), `knowledge_user` (create/view all), and internal service-desk roles with `knowledge.viewPublished`; the KCS workspace is internal only - `service_requester` has no knowledge/KCS permissions or nav entry. Authors can see their drafts and manage own draft actions; version history/restore and review marking require staff/manage capabilities.
- APIs: `GET/POST /api/knowledge` (supports `search` relevance, `status`, `category`, `audience`, `tag`, `assetId`, `mine`, `reviewStatus`), `GET/PATCH /api/knowledge/{id}`, `POST /api/knowledge/{id}/action` (`submit_review`, `publish`, `archive`, `reopen`, `mark_reviewed`), `GET/POST /api/knowledge/{id}/feedback`, `GET /api/knowledge/{id}/versions`, `POST /api/knowledge/{id}/versions/{version}/restore`, `GET /api/knowledge/suggestions` (ranked published suggestions for ticket logging/resolution) and public token endpoints `GET/POST /api/public/knowledge-feedback/{token}`. Search ranking is behind `KnowledgeSearchProviderInterface` (`LocalKnowledgeSearchProvider` default) so an external index can replace it later.
- Ticket knowledge links: incident create/update accepts published `knowledgeArticleIds`; ticket detail exposes linked article summaries and staff can link/unlink suggested articles from the knowledge panel (new-incident page shows suggestions as the form is filled). Requesters see only linked published `end_user` articles; drafts/internal articles and internal linked articles are hidden from requesters.
- UI: `#/knowledge` list cards and article modals show audience/review/helpfulness badges, review-status and audience filters, feedback voting with optional comment, owner/cadence/review metadata, Mark reviewed, version history/restore modal and public feedback link; `#/knowledge-feedback?token=...` handles tokenised public feedback without login. The knowledge form defaults to `Internal - agents only` and includes owner/review cadence fields. `php bin/knowledge-review [--tenant=...] [--due-days=14] [--json]` reports stale/upcoming reviews; `php bin/migrate-knowledge-quality [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` backfills legacy articles and initial snapshots offline.

## Service level management and SLO reporting
- One SLA matrix per tenant, spread by **CI business criticality x environment** (`slaBaseMinutes` and `slaEnvironmentFactors` in `config/itsm/*.json`), stored in `sla_levels.json` and seeded lazily (4 criticalities x 5 environments by default).
- Response/resolution targets and optional availability targets are editable per level by `core:data.manage`/legacy `app:tiny_tickets:data.manage` (Data Administrator/Data Manager), tenant administrator or master, through the data approval workflow.
- `GET /api/sla-levels`, `PATCH /api/sla-levels/{id}`; UI `#/data?tab=sla` (Data management tab). Direct SLA calendar and policy configuration writes are recorded in the data-management change log (`auditOnly` resources in the shared DataAdminRegistry).
- Service-owner reporting endpoint `GET /api/reports/service-owner` and UI `#/reports`:
  - **Owned stuff**: all CIs where `ownerId` is the signed-in user, with owned services highlighted.
  - **CMDB health**: CI refresh/revalidation due (<=90 days), end-of-support/EOL, vendor support end, compliance flag expiry and non-compliant status.
  - **SLO statistics/trends**: per owned service, current year vs last year incident totals, resolved counts, response/resolution SLO compliance %, and nearby backlog counts.
  - **KCS coverage**: published articles linked to each service; services without published coverage are listed as gaps.
  - **Backlog**: all open incidents, active changes, open problems and open service requests affecting owned services (deduplicated), plus CI risk dates. Backlog rows are clickable links to the normal incident/change/problem views or the service-request dialog (`#/service-requests?open=...`).

## Advanced CMDB, dependencies and DCIM
- Added CI types: `room`, `rack`, `network`, `switch`, `database`, `application` beside `service`, `software`, `server`.
- New CI fields: `category`, `country` (rooms; managed country list), `refreshDate`, `vendorSupportEndDate`, `complianceStatus`, `complianceExpiry`, `lastVerifiedAt`, `customFields` (JSON object), `dependsOnIds` (CI dependencies), `networkId`, `networkInterfaces` (JSON array with switch/port links).
- DCIM fields and validation: rooms (`rackCapacity`), racks (`roomId`, `rackCapacityU`), servers/switches (`rackId`, `heightU`, `rackPositionU`, `powerDrawWatts`, switch `portCount`). Rack capacity, slot overlap, room rack capacity, network/switch references and dependency existence are validated server-side.
- UI: Assets & CIs form supports the new types/fields; `#/dcim` provides cascading country -> location -> room filters (plus plain object search), an accurately positioned rack-unit grid (one explicit grid row per U), and drag/drop moving of servers/switches between empty rack slots with a confirmation popup, server-side capacity/overlap validation and visual move highlighting. The DCIM view uses the normal CI visibility scope: tenant asset viewers see the whole register; scoped/owner-only roles see permitted CIs.

## Shared core Data administration (option lists and resources)
- Data management is a **core platform capability**, not a Tiny Tickets-owned screen. `DataAdminRegistry` collects descriptors contributed by modules/plugins implementing `DataAdminContributorInterface::contributeDataAdmin(App)`. Each contribution can provide:
  - **Option lists:** `label`, `description`, immutable `base` entries and optional `actions` (`create`/`update`/`deactivate`), `fields` (`label`/`description`/`icon`/`color`/`sortOrder`/`active`), and `managePermissions`/`viewPermissions`/`approvePermissions`. `DataListService` reads and enforces these descriptors (generic CRUD at `/api/lists`); unsupported actions return `403 forbidden`, undeclared fields are ignored, and base IDs remain immutable.
  - **Data-admin resources:** a label/description, an `actions` map of action name -> `{method, path}` endpoints, optional `pathPrefixes`/`excludePaths`, `area`/`areaPrefixes` for change-log grouping, `route` for UI linking, `approval` (maker-checker) or `auditOnly` (audited direct write), and `submitPermissions`/`managePermissions`/`viewPermissions`/`approvePermissions`. The registry drives `GET /api/data-admin/catalog` (plus `meta.dataAdmin`), maker-checker staging/auditing (`App::maybeStageDataChange`, `DataAuditService`), action matching/captured IDs, and summary labels in `DataChangeService::describe()`.
- `DataAdminModule` is a core module (not listed in any app's `moduleIds`/API prefixes) and owns `/api/data-admin/catalog`, `/api/lists`, `/api/data-changes` and `/api/data-management-log`, so contributed features survive when the Tiny Tickets app is disabled. Core permissions `core:data.manage` and `core:data.approve` are granted to `app:tiny_tickets:data_admin`/`app:tiny_tickets:data_manager` (and `core:data.manage` to tenant administrators) alongside the legacy `app:tiny_tickets:data.*` permissions; descriptors can require any app-specific permission instead.
- The Data management UI (`#/data`) is a core route and exposes **Data resources** (registered resources, groups/kinds, actions, approval mode and links) plus the existing Categories/Option lists/SLA levels/Service catalogue/Approvals/Change log tabs for Tiny Tickets contributors. Data-management users also reach it from the universal user menu; Tiny Tickets keeps its Data sidebar entries when enabled. Option-list create/edit/deactivate buttons follow each list descriptor's `allowedActions`.
- Built-in Tiny Tickets resources currently contributed: `categories`, `sla_levels` (approval), `sla_calendars`/`sla_policy` (audited direct-write), `customers` with organisation/contact/site/contract areas, `routing_rules` (excluding `/api/routing-rules/test`), `support_queues`, `groups`, `service_catalog` (catalogue managers may submit), and core `lists`. Built-in Tiny Tickets option lists: `asset_locations`, `service_hours`, `availability_targets`, `asset_vendors`, `asset_operating_systems`, `asset_countries`, `service_catalog_categories`, `environments` and `service_catalog`. New built-ins/plugins add their own contributions without editing core Data management.
- Governance contributes its controlled vocabularies through `GovernanceModule::contributeDataAdmin()`: `governance_subject_types`, `governance_template_types`, `governance_control_statuses`, `governance_obligation_recurrences`, `governance_clock_anchors`, `governance_clock_stages`, `governance_obligation_evidence_statuses` and `governance_follow_up_statuses` support tenant `create`/`update`/`deactivate` entries; `governance_question_types` and `governance_intervals` are exposed read-only because their ids are code-backed. Base entries come from `config/itsm/governance.json`; tenant entries live in `tenant_value_lists.json`; Governance metadata and server validation consume active `DataListService` options (including custom subject/template/control/clock/recurrence/evidence/follow-up values). See [`governance.md`](governance.md#data-management-option-lists).
- `app:tiny_tickets:data_admin` submits data-management changes and `app:tiny_tickets:data_manager` approves/rejects them (tenant administrators also submit; master admin can approve/bypass). Every submission, decision and direct approver mutation for a contributed resource is appended to `data_management_log.json` and visible to data-management users in **Data management -> Change log** (`GET /api/data-management-log`).
- **Categories:** base categories from `config/itsm/*.json` are always included and immutable; tenants add/edit/deactivate custom categories per object type (`incident`, `change`, `asset`, `problem`, `service_request`, `knowledge`) in `tenant_categories.json`. APIs: `GET /api/categories?objectType=...`, `POST /api/categories`, `PATCH/DELETE /api/categories/{id}`.
- **Option lists:** tenant-managed lists replace formerly free-text or config-only dropdowns:
  - `asset_locations` (asset location), `service_hours` (asset service hours), `availability_targets` (asset availability target **and** SLA level availability target), `asset_vendors` (CI vendor/manufacturer), `asset_operating_systems` (CI operating system), `environments` (shared environment list + SLA matrix), `service_catalog` (service request catalogue items). Base defaults stay deliberately small: `asset_locations` only ships **HQ Office** and **Remote / home**, and `asset_operating_systems` only ships **Linux (other)**; tenant administrators add their actual offices/data centres/cloud regions and deployed OS products/versions as tenant entries. The demo seeder creates tenant entries for the demo fixtures it uses.
  - **Upgrading from the earlier larger shared base lists:** earlier releases shipped extra shared bases such as `London DC1`, `London DC2`, `Manchester DC2`, `Frankfurt DC`, `Cloud / EU-West`, `Cloud / UK-South`, `Windows Server 2025`, `Windows Server 2022`, `Windows Server 2019`, `Ubuntu 24.04 LTS`, `Ubuntu 22.04 LTS`, `RHEL 9`, `VMware ESXi 8` and `Cisco IOS-XE`. Existing assets keep stored values without runtime conversion/readers. Run offline `php bin/migrate-ci-option-lists --dry-run` then `php bin/migrate-ci-option-lists` while the app is stopped: it scans asset records and creates tenant-managed `asset_locations` / `asset_operating_systems` entries whose exact stored `id` and `label` match each referenced value not already in the current base list or an existing tenant entry. Assets are not rewritten, existing tenant entries (including inactive ones) are preserved, and repeated runs are idempotent. The script targets the generation-2 JSON tree by default and supports an existing SQLite database with `--sqlite=FILE`; see [`storage.md`](storage.md) for the complete upgrade order.
  - Base entries live in `config/itsm/lists.json`, `config/itsm/assets.json` (environments) and `config/itsm/service_requests.json` (serviceCatalog) and are immutable. Tenant entries live in `tenant_value_lists.json`.
  - Existing records keep stored values if an entry is deactivated; forms show the old value as an "(existing value)" option so edits never silently clear data. Adding a custom environment automatically extends the tenant SLA matrix for that environment; the SLA levels tab exposes **Add custom environment** for the same flow. Custom availability targets are validated across service CIs and SLA levels.
  - APIs: `GET /api/lists?listKey=...`, `POST /api/lists`, `PATCH/DELETE /api/lists/{listKey}/{id}` (core `DataAdminModule`). UI: `#/data` (**Data management**, Data resources + Categories/Option lists tabs, plus SLA levels, Service catalogue, Approvals and Change log for permitted roles).
- Forms use the managed values as selects and the backend validates them for create/new values (legacy unchanged values remain editable).
- Custom fields and network interfaces are rendered as add/remove rows (name/value lines for custom fields, structured rows for interfaces with switch selector) rather than raw JSON textareas; the detail modal shows them as readable name/value lines and tables.

## Change calendar day view
- `GET /api/changes/calendar?from=YYYY-MM-DD&to=YYYY-MM-DD` returns in-scope changes overlapping a UTC date range with summary/collision data.
- The change creation page shows an eight-day strip around the planned start, with nearby changes and a warning when a change shares selected affected CIs.

## Backlog / next ideas
- **Shared app framework abstractions (#82-#86).** Follow-through after #68/#69 so app authors stop reimplementing horizontal mechanics: generic provider operation metadata/HTTP dispatcher and shared remote client layer (#82); declarative app document/storage/lifecycle/transfer descriptors plus default document-backed privacy/archive adapters (#83); manifest/provider-driven module and service composition with explicit cross-app provider contracts (#84); declarative domain event, notification and audit projection pipeline (#85); and shared scoped CRUD/query/policy helpers plus a typed app-settings framework (#86). Preserve existing storage/bundle/API formats and domain workflows; external plugin loading, remote frontend hosting/SSO and HA topology remain out of scope.
- **Team-scoped ownership and app authorization increment (#70-#76), reworked on Milestone 11.** Shared kernel Teams & groups (`groups.json`, `/api/groups`, `config/forms/team.json`) already own tenant team identity/membership and ACL principals; support-queue routing is Tiny Tickets application configuration. Shared Teams & groups now support a `team` role-assignment/`ScopedResourceDefinition` scope and manager seam (#70 implemented); use it for Sale Sail record teams, ownership/collision visibility and explicit mail sharing modes (`owner_only` default, `team_shared`, `tenant_view_all`) on typed app settings with manager oversight/audit (#71) plus concrete examples/visibility matrix (#76); Doc Drawer team ownership and drawer/team-scoped administration/approval isolation are implemented while preserving node ACL ceilings and four-eyes (#72 implemented). App-filtered `DataAdminRegistry` catalog views/API (`?app=<appId>&includeShared=1`), `meta.appDataAdmin[appId]` metadata and `#/data?app=<appId>` are implemented over the existing maker-checker/audit flow; central `#/data` remains for cross-app data administrators (#73 implemented). Details and enterprise layering gaps are in [`design-vision.md`](design-vision.md) and [`authorization-layering.md`](authorization-layering.md).
- **README cleanup (#75; design vision #74 delivered).** `docs/design-vision.md` and `docs/authorization-layering.md` provide the contributor direction, role/visibility/auth stack and enterprise boundaries, linked from `AGENTS.md`. Slim `README.md` into a concise overview with pointers to detailed docs while relocating unique detail into owning docs.
- **Built-in Skywriter autonomous infrastructure control plane (#77; stage 1 plan `docs/skywriter.md`, slices #91–#99; #91 foundation, #92 deployment/communication contract, #93 fleet hosts/ILA pointer, #94 storage/network/IPAM/quota intent, #95 VM shells/console gateway contract, #96 approvals/leases/epochs/lifecycle governance, #97 secrets provider contract/credential hardening and #98 usage metering/billing contracts implemented, #99 planned).** Declarative desired-state infrastructure app (manifest app `skywriter`) for site/host/storage/network/VM-shell intent, policy/approval/audit/operations/observed projections and a provider seam (`SkywriterProviderInterface`) with deterministic local/mock + hardened remote mTLS adapters. External OCI services (`skywriter-control`, `skywriter-site-cell`, `skywriter-host-agent`, `skywriter-bootstrap`, `skywriter-console-gateway` + usage worker) reconcile libvirt/KVM, Ceph, OVN/OVS, PXE/Redfish and communicate with Tiny Tickets only over scoped HTTP/mTLS/token APIs (no shared core storage/DB/secrets). Stage 1 (foundation + M1 single-site declarative lifecycle) covers app contract, Docker/OCI image/compose contract, sites/KVM hosts with nullable `ilaRef` ILA pointer property, storage/network/IPAM/quota intent, VM shells/console gateway, approvals/leases/audits, external `SecretRef`-only secrets storage, usage metering with later per-use billing contracts (billing disabled by default), and Microsoft-style sentence-case menu labels. Tiny Tickets core stays dependency-free: no external infra/Keycloak/Vault/Postgres/NATS/Temporal/Prometheus dependencies or long-running controllers in core; reuse tenant/platform identity, scoped roles/policies, shared approvals, audit/events and tenant lifecycle. Stage 2/M2 = live migration/HA/fencing/rolling upgrades/multi-site federation/DR; production prerequisites #13 (MFA/OIDC/session hardening) and #69 (actorless provider credentials/remote hardening). Detailed stage 1 plan in [`skywriter.md`](skywriter.md); epic design in issue #77. #92 adds the optional multi-target `docker/core/Dockerfile`, reference Compose profiles/secret controls/mTLS overlay under `deploy/compose/skywriter/`, the external OCI image contract, `bin/skywriter-compose-check`, mounted mTLS path settings and actorless scoped provider callback endpoints (`/api/skywriter/provider/{observed,operations,usage,heartbeat}`) with idempotency receipts, payload limits and secret sanitization. #91 foundation now registers the manifest app/runtime provider, platform fleet site store (`skywriter_fleet.json`) separate from tenant app documents (`skywriter_operations.json`, `skywriter_observations.json`, `skywriter_settings.json`), namespaced roles/policies (including platform-scoped role assignments), deterministic local mock and hardened HTTP provider seam, typed settings with no secret values, events/audit, forms, en/de/ru i18n and sentence-case UI shell with Skywriter settings administration. #93 adds platform-controlled `skywriter_fleet.json` clusters, KVM hosts (nullable validated `ilaRef` ILA pointer property with search/filter/redaction, external-link UI and observed-separation lifecycle transitions), host images and host configurations, configurable approval-reference gates for enroll/reimage/retire, local mock host discovery/enroll/provision/sync/reimage/retire operations, audit/events, forms/i18n, and redacted tenant host projections. #94 adds platform storage clusters/pools, fabric profiles, networks and subnets plus tenant-scoped volumes, snapshots, quotas, IP allocation intent and network ACLs with CIDR/DNS/overlap/VLAN/MTU/port/priority validation, delete-in-use force+approval guards, quota admission hooks, local mock provider operations and storage/network pages. #95 adds tenant VM specs/pools/templates/ISO media/virtual-machine shells, lifecycle actions, snapshot/clone/template conversion, volume/network attach-detach, quota/approval hooks and audited one-time console session hand-off (hashed tokens, origin/expiry/replay validation) with local mock provider vertical slices and Virtual machines UI. #96 adds shared-approval high-risk gates for host/storage/network/quota/VM actions with four-eyes decisions, operation lifecycle requested/approved/leased/running/terminal states, epoch-fenced operation leases with hashed tokens and renew/release/expiry, provider callback stale-generation/epoch/expiry/transition enforcement, governance events/audit, operational-only lease storage excluded from exports and Approvals/leases UI. #97 adds metadata-only `SkywriterSecretRefDTO`/`skywriter_secret_refs.json` secret references with provider/purpose/scope validation, recursive secret-like/PEM input rejection, platform secret-admin permission/scope isolation, non-manager locator redaction/search safety, computed resolution status/no-value flags, audit/event metadata without locators or values, tenant-only export/clone with cleared resolution timestamps, a Skywriter settings Secret references card, and documented external `SkywriterSecretStoreInterface`/OpenBao-Vault-Docker-Kubernetes-dev adapters, rotation/revocation/break-glass runbook and #13/#69 production gates. #98 adds bounded tenant usage ingestion (`SkywriterUsageRecordDTO`/`SkywriterUsageRollupDTO`, `skywriter_usage_records.json`/`skywriter_usage_rollups.json`), data-driven metric/unit/period/source/resource validation and dedupe through provider callback/service with secret/raw-log stripping, read-only `/api/skywriter/usage` summaries/totals/filters/pagination, Usage page with quota projections/CSV export, local mock usage fixtures, `usage.recorded`/`usage.rolled_up`/`quota.threshold_reached` events, tenant export/clone/delete/read-only coverage and planned RateCard/BillingAccount/InvoiceDraft contracts; billing stays disabled in stage 1.
- **Generic Data administration collections, field permissions and resource-specific approval routing.** `DataAdminRegistry`/`DataAdminContributorInterface` power shared option-list CRUD (actions, editable fields, list-level permissions) and named resource descriptors with action paths, app enablement, maker-checker vs audited direct-write routing, audit areas and submit/manage/view/approve metadata. Remaining gaps: (1) no schema-driven generic table/collection engine for arbitrary custom resource tables; (2) permissions are resource/action-level only, with no per-field or column-level view/edit role rules; (3) `/api/data-changes/{id}/approve` uses the global Data Manager / `core:data.approve` / `app:tiny_tickets:data.approve` gate rather than routing to each resource's `approvePermissions`; (4) the generic `lists` submit gate uses global data-manage permission, so plugin/domain roles granted only list-specific `managePermissions` can bypass staging unless list-key-aware submit permissions are added. Design direction: add a `collections`/field-schema contract, core collection repository and generic FormRenderer-backed admin UI; resolve staging/approval permissions by matched resource/list and action server-side; include tenant export/clone/cascade deletion, offline migration for new persisted files, audit summaries and PHP/DOM permission/isolation tests. Out of scope: replacing bespoke module workflows with generic storage, external database administration, arbitrary schema migration/DDL.
- **Incident-side cross-record context.** Problem/service-request/knowledge context cards on incident detail beyond major-incident linked problems/known errors/changes/CIs/PIR, plus automated problem creation from recurring incidents.
- **CMDB/DCIM follow-ups.** Cable/patch-panel management, capacity/thermal heatmaps and decommissioning checks for linked upcoming changes; CMDB/CIs, dependencies, rooms/racks/networks, rack capacity/overlap and service profiles are implemented.
- **Identity/operations hardening (#13).** OIDC SSO with mockable PKCE flow, MFA/session-policy hardening, password reset/invite and auth audit (#78), SCIM 2.0 provisioning/deprovisioning and tenant quotas/rate limits (#79), attachment scanner/audit/orphan cleanup plus retention CLI (#80), and data-driven field-level permissions/redaction, bounded delegated administration (`core:delegated_admin` + `admin_area`) and HTTP/session hardening (#81) are implemented. SAML, WebAuthn and stateless multi-frontend rollout remain future work; tenant LDAP/AD JIT provisioning, AD/LDAP group-to-role mapping, admin-triggered group refresh, retention/legal holds and privacy workflows are implemented.
- **Tenant-isolated storage and scoped search (#18/#19 superseded by milestone #6).** Each tenant can use its own JSON directory, SQLite file or dedicated PostgreSQL database with monthly operational partitions, yearly archive partitions and scoped full-text search (recent active default, bounded historical/archive date ranges, exact reference/id lookup, SQLite FTS5/PostgreSQL tsvector+GIN). Tenant-runtime jobs, outbox/mail queues, blobs and cold archives live inside the tenant volume; backup/restore into a fresh tenant volume is the only upgrade/backend-change path. Optional external search/HA topology remains future deployment work.


## Contacts, requester autofill and opened-by views

- Users have job title, phone and location contact fields. LDAP/AD directory mappings include configurable `titleAttribute`, `phoneAttribute` and `locationAttribute` (defaults `title`, `telephoneNumber`, `physicalDeliveryOfficeName`).
- Tenant contact lookup (`GET /api/users/lookup?search=...`) powers requester autocomplete on the incident create form and service-request dialog for staff with on-behalf rights. Selecting a suggestion fills name, email, job title, phone and location; ticket/service-request records store requester job title, phone and location.
- User names in detail views/timelines with a user id open a contact card (`GET /api/users/{id}/contact`): job title, email link, phone link, location, roles, support groups, identity source and active status. CI chips/links open the CI detail; problem linked incidents/changes open their normal pages; report backlog/KCS/service/health links open their records.
- Workspaces include **Opened by me** filters (tickets, changes, problems, service requests) and **Authored by me** for knowledge. Requester incident views are simplified: status/search plus their own incidents only.

## Lifecycle archiving

Closed history grows without bound in any ITSM. `bin/archive-records` moves terminal incidents, changes, problems and service requests older than N days into `data/tenants/<tenantId>/archive/<year>/<type>.json` (partitioned by terminal year per tenant). Active lists exclude archived records; details remain resolvable by id but read-only; incidents expose `archived=hide|include|only`; reports include archived incidents for prior-year SLO trends. See [`docs/archiving.md`](archiving.md).

## Core ITSM rules and workflows (moved from README)


> Reference material moved from the former README during the #75 documentation cleanup; kept here so no detail is lost.

## Core ITSM rules reference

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
- Reopening (`resolved`/`closed` -> `in_progress`) clears `resolvedAt`, `closedAt`, the resolution code and notes. Resolution details can be corrected while the incident stays resolved or closed.
- A requester's public reply on a `resolved` or `closed` incident automatically reopens it to `in_progress` (internal notes and staff replies do not).
- Updates may include `version`; if it does not match the stored ticket version the API returns `409 version_conflict`.

### Configuration items (asset management)

Basic CMDB records are stored in `assets.json`. Every CI has a per-tenant human number (`CI-000001`, ...), a stable `ciNumber`, a tenant id and these common ITIL-style attributes:

| Attribute | Notes |
| --- | --- |
| CI name and description | Required name (2-120 chars) and optional description. |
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
- **Software:** vendor, version, licence type (`commercial`, `open_source`, `saas`, `freeware`, `internal`, `other`), licence count (0-1,000,000) and licence expiry.
- **Server:** hostname/FQDN, IPv4/IPv6 address, operating system, vendor/manufacturer, model, serial number and a tenant-unique asset tag.

Incident links and decommission rules:

- Staff roles with `app:tiny_tickets:tickets.update` can relate an incident to zero, one or more CIs in the incident create/edit form. Requesters cannot link CIs through the API. Linked CIs are shown in the incident sidebar as summaries (name, CI number, type, lifecycle and criticality) and `ci_links_changed` audit events (staff-only) record added/removed links.
- Decommissioned CIs are hidden from new incident links, cannot be linked to new incidents, cannot be edited and cannot be decommissioned again. Existing links to them are kept and labelled "Decommissioned".
- `POST /api/assets/{id}/decommission` requires a reason (3-500 chars), records `decommissionedAt`, `decommissionReason` and `decommissionedById`, and is refused with `409 asset_in_use` while any incident in an active status (`new`, `assigned`, `in_progress`, `on_hold`) is linked to the CI. Resolved, closed and cancelled incidents do not block decommissioning.
- `POST /api/assets/{id}/reactivate` returns a decommissioned CI to `active` and clears the decommission record (the previous reason is not retained).
- The asset register page (`#/admin/assets`) supports type/lifecycle/criticality/environment filters, a detail view with linked incidents (scoped to the viewer's incident access), and decommission/reactivate actions.
- Incident email notifications do not include linked CIs.

### Change management

Changes live in `changes.json` and get per-tenant references (`CHG-000001`, ...). Fields: title, description (what is changing), reason for change, type (`standard`, `normal`, `emergency`), risk (`low`, `medium`, `high`, `critical`), impact (`low`, `medium`, `high`), category, planned start/end (stored in UTC), affected CIs (`assetIds`, at least one), implementation plan, rollback/back-out plan, test plan. Implementation, rollback and test plans are required (10-5,000 characters each). Draft/submitted/rejected changes can be edited; approved, in-progress and past changes are read-only. Editing a rejected change returns it to draft for resubmission.

**Workflow and approval**

| From | Action | To | Who / notes |
| --- | --- | --- | --- |
| - | Create | `draft` | `app:tiny_tickets:changes.manage` (app:tiny_tickets:change_coordinator, app:tiny_tickets:change_manager, core:master_administrator). |
| `draft` / `rejected` | Submit (`POST /api/changes/{id}/submit`) | `submitted` | `app:tiny_tickets:changes.manage`. Clears any previous decision. |
| `submitted` | Approve (`POST /api/changes/{id}/approve`) | `approved` | `app:tiny_tickets:changes.approve` (app:tiny_tickets:change_manager, core:master_administrator), **not the creator**, and only when there are no collisions. Optional note up to 500 chars. |
| `submitted` | Reject (`POST /api/changes/{id}/reject`, `{reason}`) | `rejected` | `app:tiny_tickets:changes.approve`, **not the creator**. Reason 3-500 chars required. |
| `submitted` | Edit (`PATCH`) | `submitted` | `app:tiny_tickets:changes.manage`; useful to resolve collisions before approval. |
| `approved` | Start (`POST /api/changes/{id}/start`) | `in_progress` | `app:tiny_tickets:changes.manage`; blocked while collisions exist. |
| `in_progress` | Complete (`POST /api/changes/{id}/complete`, `{outcome, implementationNotes?}`) | `completed` or `failed` | `app:tiny_tickets:changes.manage`; `outcome` is `completed` or `failed` (failed/rolled back). Notes up to 2,000 chars. |
| `draft` / `submitted` / `approved` | Cancel (`POST /api/changes/{id}/cancel`, `{reason}`) | `cancelled` | `app:tiny_tickets:changes.manage`; reason 3-500 chars required. |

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

- **Full (`app:tiny_tickets:changes.viewAll`):** `app:tiny_tickets:change_coordinator`, `app:tiny_tickets:change_manager`, `core:master_administrator` - changes in assignment scope (tenant, support queue or CI) with full detail: description, reason, plans, schedule, affected CIs, approval/implementation/cancellation info, collision list, capability flags and audit timeline (`change_created`, `change_updated`, `change_submitted`, `change_approved`, `change_rejected`, `change_started`, `change_completed`, `change_failed`, `change_cancelled`).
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

Tenant business calendars (`sla_calendars.json`) define weekly working intervals in an IANA timezone, holidays and assignments to contracts, CIs/services and support groups; tenants without calendars keep the legacy 24/7 UTC behaviour. Incident targets use contract/customer entitlement -> service/CI SLA matrix -> priority defaults, while service requests and changes use the tenant SLA policy maps. `#/sla` (API `/api/sla-calendars`, `/api/sla-policy`, `/api/sla-alerts`) manages calendars, policy and alerts; ticket/service-request/change detail shows the effective policy source, calendar and pause history. `php bin/sla-check` detects near-breach/breach thresholds idempotently and queues staff escalation pointers through the outbox. See [`docs/sla-calendars.md`](sla-calendars.md).

| Priority | Label | Response target | Resolution target |
| --- | --- | --- | --- |
| `critical` | P1 - Critical | 15 minutes | 240 minutes (4 hours) |
| `high` | P2 - High | 30 minutes | 480 minutes (8 hours) |
| `medium` | P3 - Medium | 120 minutes | 1440 minutes (24 hours) |
| `low` | P4 - Low | 480 minutes | 2880 minutes (48 hours) |

- Targets are copied onto the ticket when it is created.
- The first public reply from staff (a user with `app:tiny_tickets:tickets.update`) stops the response clock; resolving or closing also stops it if it has not already been stopped.
- Moving to `on_hold` (or another configured incident pause status) pauses only the resolution clock. Leaving it adds the paused duration to the resolution due date and records pause history/events.
- Reopening adds the time spent `resolved` or `closed` back to the resolution due date, so waiting on the requester does not count against SLA.
- Changing priority recalculates both targets from `createdAt`, preserving accumulated paused time.
- Cancelled incidents are never reported as breached; their resolution state is `cancelled`.
- A pending resolution is flagged `atRisk`/near breach when it is not paused and the remaining time is at most the larger of 15 minutes or the configured near-breach percentage (default 20%) of the resolution target.

### Roles, scopes and capabilities

Role definitions live in `config/itsm/roles.json` and permission grants in `config/itsm/permissions.json`; role assignment semantics, BMC Helix-style naming and directory integration are documented in [`docs/roles-and-directory.md`](roles-and-directory.md).

| Role | Scope | Capabilities |
| --- | --- | --- |
| `core:platform_administrator` | Platform | Platform control-plane principal (`tenantId: null`): `core:admin.platform`, `core:admin.tenants`, `core:admin.storage`; provisions tenants, domains/DNS policy, storage providers/regions, app catalogue and platform health/settings. No tenant business data access unless also granted `core:tenant_administrator` assignments (specific tenants or `all_tenants`). |
| `core:master_administrator` | Global (temporary compatibility) | Temporary composition of platform administration plus an all-tenants `tenant_administrator` grant; wildcard `*`. Kept for existing installations; prefer `core:platform_administrator` plus explicit tenant-administrator assignments. Records have `tenantId: null` and are not tenant users. |
| `core:tenant_administrator` | Tenant (one or many) | Regular tenant-scoped administration role assigned over one or more tenants (`scopeType: tenant` with `scopeId`, or `all_tenants` grant) and, for pdo/pgsql/JSON, never above the tenant boundary. `core:admin.users`, `core:admin.groups`, `admin.routing`, `core:admin.notifications`, `core:admin.tenant`, `core:admin.storage`, `core:admin.mail`, `app:tiny_tickets:assets.view`/`app:tiny_tickets:assets.manage`, full incident workflow, `app:tiny_tickets:changes.viewBasic`. |
| `core:delegated_admin` | Tenant / bounded `admin_area` | Delegated tenant administration role with one or more `admin_area` scopes (`users`, `groups`, `mail`, `audit`): `core:delegated.users`, `core:delegated.groups`, `core:delegated.mail`, `core:delegated.audit`. Limited to the named area(s); cannot edit tenant/delegated administrators, grant delegated/privileged roles or change tenant settings. See [`docs/authorization-hardening.md`](authorization-hardening.md). |
| `app:tiny_tickets:incident_manager` | Tenant / queue / CI | `app:tiny_tickets:tickets.viewAll`, create/update/assign/commentInternal, `app:tiny_tickets:major_incidents.manage`, `core:admin.groups`/`routing`/`notifications`, `app:tiny_tickets:assets.view`/`app:tiny_tickets:assets.manage`, `app:tiny_tickets:changes.viewBasic`. |
| `app:tiny_tickets:incident_coordinator` | Tenant / queue / CI | `app:tiny_tickets:tickets.viewGroup`, create/createOnBehalf/update/assign/commentInternal, `app:tiny_tickets:major_incidents.manage`, `app:tiny_tickets:assets.view`, `app:tiny_tickets:changes.viewBasic`. |
| `app:tiny_tickets:change_manager` | Tenant / queue / CI | `app:tiny_tickets:changes.viewAll`, `app:tiny_tickets:changes.manage`, `app:tiny_tickets:changes.approve` (four-eyes; sole eligible change manager self-approval audited, strict toggle blocks it). |
| `app:tiny_tickets:change_coordinator` | Tenant / queue / CI | `app:tiny_tickets:changes.viewAll`, `app:tiny_tickets:changes.manage`. |
| `app:tiny_tickets:configuration_manager` | Tenant / queue / CI | `app:tiny_tickets:assets.view`, `app:tiny_tickets:assets.manage`, `app:tiny_tickets:changes.viewBasic`. |
| `core:message_gateway` | Tenant | `core:mail.agent` for message-gateway API tokens / `bin/mail-agent`. |
| `app:tiny_tickets:ci_discovery` | Tenant | `app:tiny_tickets:ci.register`, `app:tiny_tickets:ci.updateAny` for discovery/autoregistration tokens. |
| `app:tiny_tickets:service_requester` | Tenant | `app:tiny_tickets:tickets.create`, `app:tiny_tickets:service_requests.create`, `app:tiny_tickets:service_requests.viewOwn` (own submissions only; no KCS/change workspace). |

**Scoped assignments.** Each user record stores `assignments: [{role, scopeType, scopeId}]` where `scopeType` is `platform` (platform admins), `all_tenants` (tenant-admin grant across all tenants), `tenant` (`scopeId` null for the active tenant or a tenant id for a tenant-list grant), `queue` (support group/team id), `ci` (asset id), `project`, `drawer`, `team` (shared kernel Teams & groups id; team managers are role assignments at `team:<groupId>`) or `admin_area` (delegated administration). `roles` is kept as the derived distinct role list for compatibility. Multiple assignments combine additively; for example `app:tiny_tickets:incident_coordinator @ queue:Network Team`, `app:tiny_tickets:configuration_manager @ ci:CI-000001` and `app:tiny_tickets:change_manager @ tenant` on the same user. The `role`/`roles` input shorthand still creates tenant-scoped assignments; role ids themselves must be canonical namespaced ids from `config/itsm/roles.json` (old pre-namespacing keys are not accepted at runtime).

**Administration rules:**

- `core:platform_administrator` accounts (and compatibility `core:master_administrator`) create/delete tenants and manage platform control. Platform principals are control-plane records (`tenantId: null`), excluded from tenant user lists/support groups/CI ownership, and enter tenant data only through explicit `core:tenant_administrator` assignments (`tenant:<id>` or `all_tenants`). Platform administrators appoint tenant administrators and grant/revoke privileged roles; tenant administrators manage non-administrative tenant users inside their assigned tenants.
- `core:tenant_administrator` can manage non-administrative users/role assignments inside their tenant (local users in a local tenant; directory-provisioned users in an LDAP tenant); nobody can change their own roles/assignments or deactivate themselves; the last active master administrator cannot be demoted or deactivated.
- Identity namespace is enforced per tenant: a local tenant uses local accounts; a tenant with a configured directory requires every tenant account (people, tenant administrators and service accounts) to be `authSource: ldap` with an `externalId` DN. Global `core:platform_administrator` and `core:master_administrator` records (`tenantId: null`) sit in the control plane and are always local installation accounts. Local interactive accounts need a password meeting the password policy (`password_hash()` stored); LDAP interactive accounts have no local password hash. Service / API-key-only accounts have `accountType: service` or `apiOnly: true`, no interactive password, and can only use bearer API tokens.
- API tokens are per-user, hashed, shown once and restricted by type (`full`, `mail_gateway`, `sale_sail_inbound`, `sale_sail_mail_gateway`, `ci_register`, `ci_register_update`). `full` inherits the user's role permissions; other types require the corresponding role capabilities.

**Visibility and object scopes:**

- **Incidents:** `app:tiny_tickets:tickets.viewAll` at tenant scope sees every incident in the active tenant. Otherwise incidents are visible if the user is the requester, assignee, reporter, member of the routed support group, or has a queue/CI-scoped assignment granting `app:tiny_tickets:tickets.viewAll`/`app:tiny_tickets:tickets.viewGroup`/`app:tiny_tickets:tickets.update` that covers the incident's group or linked CIs. Scoped updates require `app:tiny_tickets:tickets.update` on the ticket's queue/CI (or assignee/reporter); requesters see only incidents whose requester email matches theirs.
- **Configuration items:** `app:tiny_tickets:assets.view`/`app:tiny_tickets:assets.manage` at tenant scope see/manage all CIs. Scoped assignments see only CIs they own, whose support group matches a scoped queue, or whose id matches a scoped CI; owners still get detailed My CIs/basic change information. `app:tiny_tickets:ci.register` tokens can create new CIs; `app:tiny_tickets:ci.updateAny` tokens can list/update any CI in the tenant but cannot decommission.
- **Changes:** full visibility (`app:tiny_tickets:changes.viewAll`) is filtered by assignment scope (tenant, affected CIs' support queues, or affected CI ids); CI owners without change roles still see only basic information for approved/past changes affecting owned CIs. Manage/approve actions require `app:tiny_tickets:changes.manage`/`app:tiny_tickets:changes.approve` in the change's scope and (for approval) a different user from the creator.
- **Tenant isolation:** every repository query and mutation is keyed by tenant id; tenant users cannot read or modify another tenant's data.
