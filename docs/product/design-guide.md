# Product design guide: role-serving application model

> **"after all all things should serve role responsibilities to give people the right tools and views at hand"**
> - product owner

This guide explains the machine-readable product model in [`application-model.json`](application-model.json) (validated structurally by [`application-model.schema.json`](application-model.schema.json)). The JSON is the source of truth for **what the application is for, which roles it serves, what components/contracts exist, which views fit which role and what is missing**. Code paths and `README.md` are implementation/reference detail; this model is the product/AI map.

## Why component specs and contract versioning

### What limits AI context today

- **Code is a high-resolution but low-leverage view.** A single workflow spans DTOs, repositories, services, controllers, modules, forms, frontend pages and config fragments. Without a compact definition of responsibility and boundaries, an AI (or new engineer) must rediscover intent from implementation every time.
- **Context resets between sessions/subagents.** Conversation history and component code grow faster than the useful decision context; a compact spec is far cheaper than re-reading the whole app.
- **Implicit design decisions drift.** Decisions like "no external feed fetcher in core", "controlled values use option lists" or "queue is not a shard key" live in chat/issues unless recorded in a stable model.
- **Module lists are not role views.** A feature list says what exists; it does not say whether a portfolio manager or team lead has the right information or where their gap is.

### Component specs for AI and humans

Every component entry in `application-model.json` defines:

- `responsibility` - the single job it owns;
- `owns` / `doesNotOwn` - explicit boundary (prevents logic leaking into the wrong component);
- `entities` - DTO/object contracts with `contractVersion`, source and storage shape;
- `interfaces` - HTTP base, repository contract methods, providers/plugins, CLI commands;
- `dependsOn` - dependency direction;
- `capabilities`, `docs`, `sourcePaths` - traceability to features and code;
- `specVersion` - version of the component definition itself.

Use the spec as the first context when working on a subcomponent; open code only for implementation details and tests. Keep the spec updated when boundaries/contracts change. This is the practical "API-like / microservice-ish" abstraction without pretending everything must be deployed separately.

### Versioning: what is missing and what to version

Tiny Tickets has strong module boundaries but no explicit **contract evolution policy** yet. Version these things:

1. **Persisted data generations** - e.g. JSON generation-2 tenant tree. Format changes are offline migrations (`bin/`), never runtime shims (see `docs/storage.md`).
2. **DTO/schema contracts** - `entities[].contractVersion`; increment when the object shape changes incompatibly and document migration/export impact. `TicketDTO` etc. are the public contract across services/frontend/export bundles.
3. **Repository/provider interfaces** - a changed method contract (`interfaceVersion`) needs contract tests across JSON and future SQL backends; avoid silently changing semantics (ordering, text search, nulls).
4. **Component spec** - `specVersion` increments when responsibility/boundary/public interface changes.
5. **HTTP API** - `/api/...` remains unversioned for in-shell clients; the versioned OpenAPI 3.1 contract at `docs/api/openapi.json` documents active module routes with policy metadata and coverage checks, and versioned provider paths such as `/api/tiny-tickets/v1/portal` are used where an app boundary needs them. Introduce global `/api/v1` only when external clients need an independent compatibility window.
6. **Decisions** - `decisions[]` records context, chosen option, alternatives, consequences and affected components/roles, giving traceability ("who had that idea and why") without blame.

Versioning + clear contracts gives **microservice-ready seams**: a component could later be split or a backend swapped (JSON -> SQL/search/worker) with contract tests instead of rewriting the app. Actual microservices are a deployment/ownership decision, not a prerequisite.

### Scrum/product-management definition and tracing

The model supports a Scrum-like product definition without ceremony for its own sake:

- **Roles/questions** = product vision and stakeholder map.
- **Capabilities with status (`implemented|partial|planned`)** = product backlog at feature level, each tied to a component and roles.
- **Views with roleFit ratings** = what each persona actually gets; shows not just "we built an API" but "does this role have the right tool and detail scope".
- **Gaps** = explicit missing outcomes, with impacted roles/components and GitHub issue links; gaps without an issue are product-discovery candidates.
- **Decisions** = ADR-lite record so future contributors/AI can see why constraints exist.
- **Acceptance workflow**: a new capability must declare its component, served roles/views, fit changes, gaps closed/created and docs/tests; when shipped, update status/evidence/decisions.

What this achieves: earlier visibility of missing role outcomes, better prioritisation by role impact, less accidental duplicate capabilities, and a reliable onboarding/context artifact for humans and AI. It does not replace user stories, acceptance tests or sprint planning - it keeps them anchored to the product model.

## Organization model: service-product operating model

The seven roles in the request are not one single formal standard; they are a recognizable **hybrid operating model**:

- **ITIL 4 service management** -> *Service manager*, *Service operations manager* (service commitments, operations, incidents/escalations, improvement).
- **Product/portfolio operating model** (Lean Portfolio Management / SAFe-like product governance) -> *Product owner*, *Product area owner*, *Portfolio manager*, *Strategic product manager* (goals, backlog, roadmap, area dependencies, investment/capacity, strategy-to-outcome traceability).
- **Line/people management** -> *People manager / team lead* (capacity, ownership, skills, handoffs, escalations and operational queues).

We model this as three axes - **service**, **product/portfolio**, **people** - with a shared governance lens. Existing RBAC roles are process/tool capabilities mapped underneath (`systemRoles`); organization roles are product personas for now, not automatically new permissions.

### View fit scale

`viewFitScale` defines a common 0-4 rating used for every view x role:

| Rating | Label | Detail scope | Meaning |
| --- | --- | --- | --- |
| 0 | `not_applicable` | none | Not relevant; should not be shown by default |
| 1 | `context` | headline | Occasional context only; no drill-down |
| 2 | `oversight` | summary_trends | Summary/trend/rollup; drill-down explicit |
| 3 | `operational` | scoped_detail | Working scoped detail to act |
| 4 | `primary` | owner_detail | Primary ownership workspace with full relevant detail/actions |

Each role also lists `detailsNotNeeded`, acknowledging where more data is not better (e.g. portfolio manager does not need raw ticket comments or staff HR data).

### Role summary

| Role | Main question | Highlights now | Priority gaps |
| --- | --- | --- | --- |
| Service manager | Is this service meeting its commitments, and what needs attention? | Service profile workspace, service-owner report, SLA matrix/calendars/alerts, incident/change/problem/request queues, contracts, CSAT/PIR/actions, KPI reports with customer/contract dashboards and scheduled delivery, CMDB/compliance | Dedicated service/product risk register |
| Service operations manager | Are services operating reliably across the organization? | Operations dashboard, major-incident command/comms, incident/change/problem queues, routing, change calendar/freeze, SLA clocks/alerts, vulnerabilities, service profiles, durable jobs, monitoring ingestion role/recipe, outbound webhooks/event stream | In-app notification inbox, team workload/skills depth |
| Product owner | What should the team improve next, and did delivered work achieve its outcome? | Rich service catalogue, Work Plaza portal, releases, shared tasks/approvals, change templates/calendar, CSAT/PIR/actions, knowledge, saved views, KPI reports | In-app notification inbox/Work Plaza approval alerts, product goals/backlog/outcome workspace, advanced workflow orchestration |
| Product area owner | How do products or services in this area fit together? | CMDB dependencies, service profile workspace, service report, contracts, change/SLA context, project portfolio roadmap/report | Product area hierarchy/overview, cross-product risks/investment/outcomes, product goals alignment |
| Portfolio manager | Where should investment and capacity go across the portfolio? | CMDB/lifecycle data, contracts, service report, vulnerabilities, tenant governance/audit, project cost/portfolio delivery rollups, KPI reports | Portfolio inventory/cost/chargeback/demand/prioritisation, dedicated service risk register, product-area/strategy model |
| Strategic product manager | Are products and services moving toward the intended strategic outcomes? | Service-owner trends, portfolio delivery report/PRINCE2 governance, CSAT/vulnerability exposure, KPI reports | Strategy-to-product traceability, outcome measures, roadmap themes/assumptions, portfolio prioritisation |
| People manager / team lead | Does the team have the capacity, ownership and information to do the work? | Operations dashboard workload, group/queue operations, incidents/changes/problems/requests, shared tasks/approvals, saved views, KPI reports | Team capacity/skills/handoff workspace, advanced workflow orchestration |

## Using the model

```sh
# High-level role/component/gap summary
php bin/product-model

# One role: question, responsibilities, view fit, details not needed, gaps
php bin/product-model --role=service_manager
php bin/product-model --role=service_manager --features

# Full role x view fit matrix (markdown)
php bin/product-model --matrix

# Gap register and decision log
php bin/product-model --gaps
php bin/product-model --decisions

# Machine queries (jq)
jq '.organizationModel.roles[] | {id, mainQuestion}' docs/product/application-model.json
jq '.views[] | select(.roleFit.portfolio_manager >= 3) | {id, status}' docs/product/application-model.json
jq '.gaps[] | select(.affectedRoles | index("product_owner")) | {id, title, issues}' docs/product/application-model.json
```

The PHP suite validates internal references: every role capability/gap, capability component/role/view, view component/roleFit, decision/component/role and gap/role/component reference must resolve; system role ids must match `config/itsm/roles.json`; view fit values are 0-4.

## Maintenance rules

1. **New feature/capability:** add or update a capability with `status`, `componentId`, `roles`, `views`, docs/source paths and issues. If it closes a gap or changes a role's fit, update both.
2. **New component/interface/DTO:** add `specVersion`, `responsibility`, `owns`/`doesNotOwn`, `entities` with `contractVersion`, `interfaces`, `dependsOn`. Keep code paths as references.
3. **New view:** define purpose, content sections, component ids and `roleFit` for all seven organization roles (0 allowed); add planned views before building so the target outcome is visible.
4. **New gap:** give role impact, component impact, severity, status and issue link when one exists. A gap without an issue is a candidate for the GitHub backlog.
5. **Significant design decision:** append a `DEC-###` entry with context/decision/rationale/alternatives/consequences/components/roles; supersede rather than rewrite history.
6. **Role model:** existing `systemRoles` are mapped as hints; do not grant permissions merely because a view fit exists. Permission changes follow normal security review.

## Decisions accepted (2026-12-17)

1. **Organization roles are product personas** mapped to existing RBAC roles for now. Scoped governance read views come first; real dedicated roles/permissions are introduced only when a persona needs actions that differ from current operational roles (`DEC-009`).
2. **Keep `/api/...` unversioned for now.** Contract versioning lives in component `specVersion`, DTO/interface `contractVersion` and offline data generations; the Work Plaza self-service portal plugin/app (`DEC-031`) owns `/api/plaza` with manifest `apiVersion: v1`, provider app routes use `/api/tiny-tickets/v1/portal`, and the OpenAPI 3.1 contract at `docs/api/openapi.json` documents active `/api` routes with policy metadata; introduce global `/api/v1` path versioning only when an external/remote client requires an independent compatibility window (`DEC-010`).
3. **First governance slice: Service profile workspace** (`DEC-011`). It is implemented at `#/services` / `#/services/:id` via `GET /api/services` and `GET /api/services/{id}/profile`; see [`service-profiles.md`](../service-profiles.md). It composes existing components through a shared `ServiceProfileService` read model reused by the service-owner report.
4. **Fit scale: numeric 0-4 plus labels** (`DEC-012`) - `not_applicable`, `context`, `oversight`, `operational`, `primary`, with matching detail semantics as documented above.

5. **Project delivery is a tenant-configurable Scope Crepe workspace plugin** (`DEC-014`) at `#/projects` with a project-local tree, scoped project roles (`project_product_owner` etc.), private live standup prep/order/timer, configurable methodology ceremony panels, project-aware incident/problem pointers, and hidden routes/nav/meta when disabled; see [`project-management.md`](../project-management.md).

Follow-up governance slice implemented: **Service operations dashboard** (`DEC-013`) at `#/operations` / `GET /api/operations/dashboard`, composing visible services/incidents/changes/problems/requests/risks/workload; see [`operations-dashboard.md`](../operations-dashboard.md). 6. **Plugin navigation and durable ceremony artifacts** (`DEC-015`): plugins switch the entire context sidebar behind a slim app rail (Tiny Tickets entries revealed via the TT rail icon), and completed ceremonies freeze into immutable records with snapshots, action items, print/JSON/Markdown export and links from project overview and sprint review; see [`project-management.md`](../project-management.md).

7. **Doc Drawer documentation plugin** (`DEC-016`): tenant-configurable `/drawer` workspace with WYSIWYG Milkdown Markdown editor (image paste/uploads), dynamic markdown-it rendering with section/children indexes, immutable JSON revisions and line diff, content-addressed versioned files, drawer-scoped role foundation and browser-print PDF export (no server Chrome); see [`doc-drawer.md`](../doc-drawer.md).

8. **Doc Drawer approval and access control** (`DEC-017`): page saves always create drafts; publishing requires review/approval (normal 4-eyes with audited sole-approver self-approval unless another eligible publisher/admin exists or tenant strict four-eyes is enabled; restricted content requires drawer admin/higher), readers see only published revisions, and drawer Access manages user/support-group/AD-directory-group ACLs per drawer role with restricted page overrides; see [`doc-drawer.md`](../doc-drawer.md).

9. **Backlog and application-model reconciliation (2026-12-23, `DEC-058`):** resolved/implemented features (rich service catalogue, Work Plaza, release/SLA/major-incident/shared-workflow, durable jobs, reporting read models/KPI suite, OpenAPI bot actor contract) are reflected in capability/gap/view status and role summaries; remaining open gaps are product goals/backlog/outcomes, product area/portfolio/strategy/team-capacity workspaces, dedicated service risk register, advanced workflow orchestration and future IAM extensions (SAML/WebAuthn/stateless rollout); enterprise IAM hardening #78-#81 is implemented. PostgreSQL partitioning/archive partitions and scoped full-text search are implemented (`DEC-059`). See [`application-model.json`](application-model.json) and [`itsm-modules.md`](../itsm-modules.md#backlog--next-ideas).

10. **PostgreSQL partitioned storage and scoped search (2026-12-23, `DEC-059`):** PostgreSQL PDO application store with monthly time partitions for tickets/changes/problems/service_requests, yearly archive_records partitions, GIN tsvector search, indexed exact reference/id lookup, shared SQLite FTS5/search contract with recent-by-default and bounded history/archive date validation, read-only mode and PostgreSQL job repository wiring are implemented (now per-tenant under `DEC-060`).
11. **Tenant-isolated volumes, app bindings and platform control plane (2026-12-23, `DEC-060`):** a local JSON platform control plane sits behind `PlatformControlClientInterface` above physically isolated tenant volumes (JSON directory, SQLite file or dedicated PostgreSQL database) including blobs, cold archives, jobs, outbox, mail queues and app namespaces. Each tenant profile has a default volume, blob store and optional per-app record/blob bindings (`appBindings`); app data defaults to `apps/<appId>/` and blobs to `blobs/<appId>/`, and every binding belongs to exactly one tenant. Tenant-aware login resolves `/t/<slug>/`, domains/subdomains, query/body or selector before auth; duplicate emails are allowed across tenants; pre-auth branding and path-scoped sessions are tenant-scoped; `/api/control` is platform-only. App modules declare storage namespace/migrations, provider/consumer scopes, events and frontend/API mount metadata; cross-app calls use provider contracts with local/remote adapters and tenant-scoped app event outbox/inbox. Role model: `core:platform_administrator` (platform scope) plus `core:tenant_administrator` assignments over a tenant list or explicit `all_tenants` grant; `core:master_administrator` is a temporary compatibility composition. Tenant storage profiles encrypt write-only credentials and support blob path/region; changing backend starts a fresh volume after confirmation. Upgrades/backend changes use portable whole-tenant backup/restore into fresh volumes across all bindings (`bin/tenant-backup`/`bin/tenant-restore`, API routes); global `TINY_TICKETS_STORAGE` and backend migration scripts are removed.

12. **Milestone 9 rework and authorization direction guides (2026-12-25, `DEC-061`):** [`design-vision.md`](../design-vision.md) is the direction guide and built-in vs plugin/app contributor guide; [`authorization-layering.md`](../authorization-layering.md) documents the layered role/visibility/scoping/authorization model, read-vs-work-vs-admin contract, Milestone 9 increment designs and the honest enterprise universal-layering gaps. Both are linked from `AGENTS.md`, `README.md`, architecture/roles/platform/scoped-resource docs and the product model. Milestone 11 framework abstractions are implemented and Milestone 9 items are reworked as an increment over them: #70 team scope/manager seams over shared Teams & groups, #72 Doc Drawer team/drawer administration/approval scope and #73 app-filtered Data management are implemented, Sale Sail teams/ownership/mail modes (#71), Sale Sail examples/visibility matrix (#76) and README cleanup (#75) remain; the design-vision/contributor guide (#74) is delivered.

13. **3.x federation, standalone frontend, identity federation and HA roadmap (2026-12-25, `DEC-062`):** GitHub milestones 12/13 and issues #87-#90 capture the 3.x direction and design-time assumptions: install-to-install app federation/versioned provider API v1 (#87), standalone/remote app frontend deployment/auth contract (#88), cross-install identity federation (#89) and stateless multi-node Tiny Tickets/PostgreSQL HA topology (#90). Separate-database federated installs use provider APIs/events; one logical installation HA needs shared control plane/sessions/secrets/blobs/rate limits and concurrency-safe PostgreSQL writes. LDAP remains a per-install credential baseline, not SSO; retired pre-namespacing role names have no runtime aliases. All four 3.x items (#87-#90) are now implemented (DEC-075..DEC-078).

14. **Standalone/remote app frontend deployment and sessionless auth (2026-12-27, `DEC-076`):** manifest `frontend.mode`/`frontend.standalone` contract (origin/allowedOrigins/redirectUris/entry/assetBase/cacheBusting/locales/CSP/build), remote apps excluded from the in-shell rail/registry, public tenant-aware bootstrap/health contracts with registry-derived provider operations, sessionless tenant OIDC authorization-code + PKCE login with hashed one-time codes and rotating refresh tokens exchanged for delegated app tokens, exact-origin CORS/CSP/CSRF rules, metadata-driven standalone client, OpenAPI metadata and lifecycle/docs/tests are implemented; bundled in-shell mode is unchanged. See [`standalone-apps.md`](../standalone-apps.md).

15. **Trusted OIDC/IdP identity federation for cross-install users (2026-12-27, `DEC-077`):** tenant-configured trusted issuer/audience/client registry (write-only encrypted HS256 secret or JWKS, allowed domains, claim mapping, non-admin role mappings, optional scope ceiling and connected-installation peer binding), public provider discovery, sessionless signed-assertion exchange with replay protection and no bearer/app-token chaining, mapped/JIT tenant users and short-lived delegated tokens subject to current grants/actor/peer policies, audit/lifecycle/export boundaries, Administration provider management and mocked HS256/RS256 tests are implemented; LDAP remains per-install (not SSO), SAML/WebAuthn remain future work, and stateless multi-node PostgreSQL HA (#90) is implemented in DEC-078. See [`identity-federation.md`](../identity-federation.md).

16. **Stateless multi-node Tiny Tickets and PostgreSQL HA topology (2026-12-27, `DEC-078`):** explicit HA mode with shared PostgreSQL control plane behind `PlatformControlClientInterface`, shared session handler, shared throttles/rate limits/jobs/outbox, shared blob root/object-gateway adapter for attachments/Doc Drawer/cold archives, `/api/health/live` and `/api/health/ready` checks plus `503 ha_not_ready` gating, readiness/storage rejection of node-local JSON/SQLite/native-session/local-blob configurations, PostgreSQL connect/serialization retry/timeouts/advisory document locks, one-off `bin/postgres-migrate` admin process and active-active web/worker over one writable PostgreSQL primary + managed failover/fencing runbooks are implemented; single-node deployments remain compatible and multi-master/active-active cross-region DBs remain out of scope. See [`ha-operations.md`](../ha-operations.md).

17. **Skywriter stage 1.5 functional single-site KVM MVP (2026-12-27, `DEC-080`):** reference `skywriter-control` provider v1 service and `skywriter-host-agent` for one KVM/libvirt host (fake backend for tests/demo; metadata-only storage/network), core `allowPrivateHosts` self-hosted HTTPS opt-in and transport TLS/mTLS option forwarding, `bin/skywriter-mvp-certs`/`bin/skywriter-mvp-setup`, preflight/interactive `bin/skywriter-kvm-demo` same-host and remote-core API helper (API-token guidance, tiny BusyBox VM, check-only/stop), Compose/systemd MVP assets, getting-started guide and real-HTTP integration tests are implemented; Python/control/host services remain separate workloads and core stays dependency-free. See [`skywriter-getting-started.md`](../skywriter-getting-started.md) and [`skywriter.md`](../skywriter.md) §14.

Remaining priority product gaps (aligned 2026-12-27, see DEC-058/DEC-059/DEC-060/DEC-061/DEC-062/DEC-075/DEC-076/DEC-077/DEC-078/DEC-079/DEC-080/DEC-081): #70 team scope/manager seam over shared Teams & groups, #72 team-owned Doc Drawer scoping and #73 app-scoped data management views are implemented; sales team ownership (#71, #76); README cleanup (#75; design vision #74 delivered); install-to-install app federation and versioned provider API v1 (#87 implemented, DEC-075) standalone/remote app frontend deployment and sessionless auth (#88 implemented, DEC-076) identity federation (#89 implemented, DEC-077) and stateless PostgreSQL HA (#90 implemented, DEC-078); built-in Skywriter autonomous infrastructure control plane (#77, stage 1 plan in [`skywriter.md`](../skywriter.md) and slices #91-#99; #91 foundation, #92 deployment/communication contract, #93 fleet hosts/ILA pointer, #94 storage/network/IPAM/quota intent, #95 VM shells/console gateway contract, #96 approvals/leases/epochs governance, #97 secrets provider contract/credential hardening, #98 usage metering/billing contracts and #99 mock-provider verification/demo fixtures/docs closure implemented — stage 1 complete; #113–#117 reference control/host-agent functional single-site KVM MVP implemented in stage 1.5 (DEC-080); stage 2/M2 milestone 14 #100–#119 (provider-contract foundation #100, durable plan orchestration #101, site cells/signed snapshots/autonomy/relay #102 and control-plane HA/leader-epoch/fencing/failover readiness #103 implemented; remaining planned, not implemented)); dedicated service/product risk register; product goals/backlog/outcome workspace; product area overview; portfolio inventory/cost/demand/prioritisation; strategy traceability; team capacity/skills/handoffs; advanced cross-parent workflow orchestration; knowledge quality feedback/versioning/suggestions #11 is implemented; and explicit enterprise universal authorization/identity/operations layering beyond the application framework (policy engine, org/team hierarchy, federation, SoD, KMS/WORM/SIEM, HA/runtime isolation - see [`authorization-layering.md`](../authorization-layering.md#where-enterprise-systems-still-need-deeper-universal-layering)). Enterprise IAM/operations hardening #13 is implemented through #78 (OIDC/MFA/reset/session/auth audit), #79 (SCIM/quotas), #80 (attachment/retention hardening) and #81 (field-level permissions, delegated admin scopes, HTTP/session hardening), with SAML and WebAuthn/passkeys remaining future work; stateless multi-node HA is implemented (DEC-078).

18. **Skywriter stage 2/M2 plan (2026-12-27, `DEC-079`):** GitHub milestone 14 and slices #100–#119 plan one evolving provider contract/capability handshake (no v1/v2 compatibility fallback), durable multi-step plans/compensation, site cells/signed snapshots/autonomy/relays, control-plane HA/leader epochs/fencing, host maintenance/drain/live migration/rebalance/host replacement, policy-bounded self-healing, rolling upgrades, cross-site backup/replication/DR with restore validation, observability/stale-site alerts, production enrollment/PKI/rotation gates, metered billing/showback/chargeback contracts (billing disabled by default), optional async ILA/host packaging/backup adapter contracts, CMDB correlation/provenance (#118), guest image catalog/cloud-init seed provisioning and image helper (#119), and integrated mock/demo/docs closure. Foundation #100 (`SkywriterProviderContract`, M2 vocabularies and local fixtures), durable multi-step plan orchestration #101 (`SkywriterPlanService`/`skywriter_plans.json`, dry-run preview, DAG/approval/lease/epoch execution, durable job resume, fenced callbacks, compensation/rollback and Plans UI), site cells/signed snapshots/autonomy/relay #102 (`SkywriterSiteCellService`/`skywriter_fleet.json` site cells+snapshots, digest/generation/expiry/replay validation, offline autonomy and relay bounds/topology, Site cells UI and site-detail cards) and control-plane HA/leader-epoch/fencing/failover readiness #103 (`SkywriterControlPlaneService`/`skywriter_fleet.json` control-plane projection, HA settings/failover endpoints, leader epoch/fencing-token validation, stale callback/lease rejection, site/host fencing, HA overview/settings status) are implemented (DEC-081/DEC-082/DEC-083/DEC-084); the remaining slices are planned, not implemented. Core stays dependency-free and no multi-master/active-active cross-region database claim is made. See [`skywriter.md`](../skywriter.md) §13.

19. **Skywriter stage 2 provider contract foundation (2026-12-27, `DEC-081`):** `SkywriterProviderContract` defines one evolving `v1-2026.12` provider contract with bounded `supportedFeatures` and exact mismatch/unsupported-feature errors (no v1/v2 fallback), request/response envelopes and correlation/idempotency/leader-epoch header helpers; local mock, HTTP adapter and reference control/host-agent services share the contract handshake; data-driven M2 vocabularies are exposed in metadata and localized en/de/ru; deterministic local failure/offline/stale-epoch/timeout fixtures and PHP/Python/DOM tests cover the foundation. Remaining stage 2 slices #104–#119 are planned/not implemented; #101 is implemented in DEC-082, #102 in DEC-083 and #103 in DEC-084; see [`skywriter.md`](../skywriter.md) §13.
20. **Skywriter durable multi-step plans and compensation (2026-12-27, `DEC-082`):** `SkywriterPlanDTO`/`SkywriterPlanStepDTO` and operational-only `skywriter_plans.json` provide bounded tenant plans with data-driven types/step kinds, DAG/cycle/resource/maintenance-window validation, provider `plans` feature gating and side-effect-free dry-run previews. `SkywriterPlanService`/`/api/skywriter/plans` orchestrate dependent steps through shared `skywriter_plan` approvals, plan leases/epochs, deterministic typed operations/idempotency keys, durable `skywriter_plan_advance` jobs, fenced operation/`provider.plans` callbacks, pause/resume/cancel/retry/timeout and explicit compensation/rollback steps; `plan.*`/`plan.step_*` events/audit, requester notifications, `skywriter_plan` policy/`app:skywriter:plan.manage`, OpenAPI/i18n, Plans UI/forms and export/delete/read-only tests complete the slice. No workflow engine or core dependency is added; #102 is implemented in DEC-083, remaining #104–#119 are planned/not implemented.
21. **Skywriter site cells, signed snapshots, autonomy and relay topology (2026-12-27, `DEC-083`):** `SkywriterSiteCellDTO`/`SkywriterSiteSnapshotDTO` in platform `skywriter_fleet.json` (`site_cells`/`site_snapshots`) provide validated site-cell lifecycle/topology metadata and signed desired snapshot metadata without key material. `SkywriterSiteCellService`/`/api/skywriter/site-cells` and `/api/skywriter/sites/{id}/snapshots` implement enroll/rotate/revoke/heartbeat/refresh/sync/relay-ack and snapshot create/list/show/verify with canonical SHA-256 digest, monotonic generation, site binding, expiry/signature/tamper/replay/stale rejection, provider `site_cells` feature gating and local mock/HTTP contract methods; autonomy projection evaluates offline thresholds/staleness/snapshot/buffer/relay state, relay topology rejects cycles and hop-limit excess, provider heartbeat callbacks fence stale/duplicate timestamps, and `skywriter_site_cell`/`skywriter_site_snapshot` policies expose redacted tenant read-only projections while platform records stay out of tenant exports/deletion. `site_cell.*`/`site.snapshot_*` events/audit, Site cells UI/detail, site-detail cards/forms/i18n/OpenAPI/docs/tests complete the slice; the external site-cell daemon/PKI/reconciliation remain out of core scope and #104–#119 remain planned/not implemented.
22. **Skywriter control-plane HA, leader epochs, fencing and failover readiness (2026-12-27, `DEC-084`):** `SkywriterControlPlaneDTO` in platform `skywriter_fleet.json` (`control_plane`) projects a single-writable-leader HA topology with leader node/epoch/deterministic fencing token, quorum/nodes, readiness, replication lag/staleness, failover and fenced metadata. Non-secret `haMode`/`failoverEndpoints`/`readReplicaMaxLagSeconds` settings and provider `controlPlaneStatus`/`failoverControlPlane` enable bounded allowlisted HTTPS failover-endpoint retries preserving correlation/idempotency headers and local mock simulations; leader epoch/fencing token propagation fences stale callbacks and old leases/operations (`stale_leader_epoch`/`stale_fencing_token`), unsafe readiness states block writes/leases/callbacks while reads stay available, and platform site/host fence/unfence actions guard stale agents (`site_fenced`/`host_fenced`). `skywriter_control_plane`/fencing policies, audited `control_plane.*`/`*.fenced` events, HA overview/settings status UI, `bin/migrate-skywriter-ha-fencing` offline migration and docs/Compose/HA runbook complete the slice; external control-plane HA/leader election and multi-master/active-active DBs remain explicitly out of scope and #104–#119 remain planned/not implemented.
