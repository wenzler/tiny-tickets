# Role-centered UI overhaul — design brief and decisions

**Status:** design-only milestone [18 — Role-centered UI overhaul — design](https://github.com/wenzler/tiny-tickets/milestone/18), tracked as issues **#153–#159**.
**Sequencing:** this milestone defines the UX/IA and paired backend/UI acceptance. It does not implement UI code. UI implementation is bundled into the backend feature slice that makes it real (milestone 16 issues and later AppModel ports), following the design specs produced here.
**Framework dependency:** the framework redesign (milestone 17, #133–#152) supplies AppModel objects/methods/screens, scoped capability RBAC, app-owned role packs, team hierarchy/ownership, context-aware effective access, reports/query contracts and caching. This UI design consumes those contracts; it does not create a parallel authorization/navigation model.

## 1. Product framing

- Tiny Tickets + Work Plaza are the ITSM/service workspace: nearest analogues are BMC Helix ITSM + BMC Digital Workplace — service catalogue, requests, approvals, incidents, changes, CMDB, knowledge and fulfilment.
- Skywriter is a focused, "feature-poor Azure" cloud-management UI for infrastructure that links into the CMDB and Work Plaza service requests. It will use its own external/backend handlers and industry-standard Linux tooling (for example `monit`-style monitoring, Ansible-style day-2 configuration management, libvirt/QEMU, Ceph/RBD, OVN/OVS) without loading those tools into dependency-free core.
- Tiny Tickets incidents linked to Skywriter CIs can later integrate through explicit references/provider hooks.
- The suite is an all-in-one IT service company platform (with a minimal invoicing app later), but **every app must be usable alone**. Core (the IT/SM management framework) provides registries/contracts; TT, DD, SC, SS, SW and later billing are apps on top. Do not make one app require the UI/schema of another unless explicitly configured.
- **Search is app-centric, always.** No global cross-app search. Cross-app lookup happens through explicit provider/API endpoints (for example Scope Crepe looking up incidents/problems). Do not build global search, global favorites or a mega-portal.

## 2. Competitor-informed placement decisions

We blend patterns rather than copy one vendor:

- **Azure Portal / AWS / GCP:** resource-centric hierarchy, resource pages with Overview/Health/Configuration/Access/Activity/Monitoring/Cost tabs, role-specific home dashboards, diagnostics separated from normal operations, quotas/budgets/cost visibility. No global search requirement here — keep app-local object search.
- **vSphere / Proxmox:** hypervisor/inventory tree, host and VM detail tabs (summary, monitor/alerts, configure, snapshots/backups, console, permissions, events), clearer hypervisor/VM terminology.
- **ServiceNow / JSM:** persona workspaces, queues, approval inbox with human accountability, service/CI/service request separation, role dashboards/reports vs object lists.
- **Datadog / Grafana:** live operational dashboard blocks vs saved views vs alerts with ownership/acknowledgement/suppression history vs historical analysis; drill-down from every block/alert to resource/list.

## 3. App-local navigation and persona homes

- App rail + per-app sidebar/object tree/workspace navigation built from effective access; no role-hardcoded menu list.
- App-local search/object lookup; breadcrumbs and workspace/team/site/project context inside the app.
- No raw control-plane artifacts in normal navigation; no fake/placeholder links for backend features not yet built.
- Persona home is a curated **role dashboard** of blocks grouped by area (not flat object lists). Blocks are role-focused by default and can be collapsed/reactivated by the user without changing the underlying report data.

| Persona | Home blocks (role defaults) |
| --- | --- |
| **Platform operator/admin** | Fleet/site capacity and headroom, health/drift/offline hosts, failed/stuck operations, open alerts, pending platform approvals, upgrades/DR/backup readiness, provider/runtime status; runtime diagnostics link separate. |
| **Site operator** | Site capacity/headroom, host/VM/storage/network health, alerts, backup/recovery state, failed/stuck operations, pending approvals, activity. |
| **Tenant owner/team manager** | Team VMs/storage/snapshots, quota/capacity and headroom, usage/cost/showback blocks, team alerts, requests/automation status, pending approvals (provision/cost/destructive), access/SSH keys. |
| **Team member/internal customer** | Team resources they can use, allowed VM actions/console, request/automation status, relevant alerts, team quota/cost view. |
| **Approver/manager** | Pending approvals in this app with requester, target resource name/type/site, action, cost/impact, approval chain/eligible approver, decision/reason/history. |
| **Service desk/fulfilment** | Owned/queue service requests including waiting/stuck automation and manual recovery links. |

## 4. Skywriter cloud-management UX

- **Team workspace / My machines:** essential first-class home in Skywriter alongside platform ops. Shows team-owned and shared/consuming VMs with allowed actions (start/stop/reboot/snapshot/console/delete request etc.), quotas/headroom, team storage/backups, usage/cost, alerts, access/SSH keys and request/automation status. Scope to a few clear screens; this is the natural cloud-management action surface, not Work Plaza.
- **Work Plaza inventory boundary:** Work Plaza's "My products"/subscription inventory is order/subscription inventory for catalogue offerings and can show monthly cost and linked Skywriter resource/status. The resource is administered in Skywriter; accept a visible drift/link state when a resource is changed/removed elsewhere. Work Plaza is self-service catalogue/request/approval; Skywriter is resource lifecycle/action surface. Provide cross-links, not duplicated action UI.
- **Platform operator home:** fleet/site/zone capacity/headroom, health/drift/offline/crashes, failed/stuck operations, alerts, upgrades/DR readiness, provider/runtime status. Provider capability/leader-epoch/fencing/raw callback details live under Platform > Runtime diagnostics.
- **Site workspace:** site overview/capacity/headroom, health/drift, hosts, workloads/VMs, storage, networks, quotas, alerts, approvals, cost/usage, activity. Site cells/signed snapshots are internal runtime concepts: hide under Platform > Runtime diagnostics or present plain-language "Site automation/runtime sync" only for platform/site operators, never primary nav for ordinary operators.
- **Host page:** rename UI **Hypervisors** or **Physical servers**; **Hypervisor images/KVM OS images**, **VM images** for guest images. Platform fleet view shows host capacity/health/maintenance/rollout and ILO link; tenant operators get a clear read-only fleet inventory or no host nav if not relevant. Tenant-scoped CMDB links are shown; platform-only CMDB cards are hidden from tenant roles with an explanation of scope instead of a dead "no permission" card.
- **Host detail:** Overview/capacity, Maintenance/Upgrades/rollout, Storage/Network, Activity/Diagnostics, Permissions/ownership, ILO external link. Keep ILO only a nullable clickable link; no ILO automation/credentials.
- **VM list/detail:** list with primary action + overflow menu (no overflow/wrapping button soup); dedicated VM workspace/detail page with tabs Overview/Health, Configuration, Console, Volumes/Networks, Snapshots, Activity/Operations, Monitoring/Alerts, Backup/Recovery, Cost/Usage, Access/Owner/Team, Audit.
- **Diagnostics separation:** raw provider operations/callbacks, leases/epochs/fencing, raw plan editor, site cells, control-plane HA/leader, provider capability internals are Platform > Runtime/Diagnostics. Normal Activity uses human language: action, target name + ID, site, requester, approver/chain, timestamps, outcome, error summary.
- **Upgrades/DR/healing/alerts:** platform fleet lifecycle/rollout/recovery/healing rules only; platform/site operators see rollout batches/health/rollback/drift; tenant roles only see relevant alerts/backups/recovery for owned/shared resources. Alerts show ownership/assignment, acknowledgement/suppression history, resource/incident links and native-vs-external source boundary; external Prometheus/alerting ingestion is not implemented and is labelled as such.
- **Settings:** split Workspace settings (tenant-level usable fields) vs Platform provider/runtime settings (platform-only allowlist/mTLS/HA/provider fields). Gear link in app header for users with read/manage capability; Administration > Infrastructure > Skywriter settings for admin shell. Tenant admins never see dead platform-only fields.
- **Fleet configuration management:** day-2 configuration/SSH trust/Ansible-style execution is an external provider/worker concern tracked in milestone 19; Skywriter UI shows desired profiles/assignments/approvals/drift only when real. Guest image/cloud-init boot provisioning stays separate from day-2 configuration.

## 5. Reports, role dashboards and saved views (app-local)

Decisions:

- Reports are **app-local**. No cross-app report/search catalog. No scheduled exports/subscriptions for new UI. No user-configurable report/dashboard builder — curated role dashboards only.
- **Role dashboards** are composed of report blocks grouped by area/domain. Defaults are role-focused (manager vs operator vs team owner vs approver shifts numeric detail/scope; overall health and "my areas" blocks). Users may collapse/expand/reorder/activate blocks from the role's allowed set, but blocks serve the same server-computed report data and effective-access scope. No free-form authoring.
- **Saved views** are app-local saved list query/filter/sort/group presets (personal/team/tenant-shared according to policy), built from the AppModel query contract; they are shortcuts to object lists, not reports or separate pages.
- **Operational dashboard blocks** are live decision blocks with drill-through to filtered lists/details; each block declares question, persona/role default, scope, data freshness/source, required permissions/fields, drill target.
- **Analytical reports** are curated app-local reports with time range/grouping/export/print; no schedule, no report builder.
- Keep role dashboard primitives generic in framework #139/#152 (block definitions, default-role layout, collapse/reactivate personal prefs, cached report blocks, effective-access scoping), while each app owns its block/report definitions.
- Competitor pattern: Azure/AWS/GCP role/cost/health dashboards + ServiceNow/JSM manager dashboards; but deliberately simpler/curated.

## 6. Ownership, CMDB, service and cost/showback model

- **One ownership model aligned with ITIL/CMDB.** Do not invent separate Skywriter ownership semantics. Model resources as CIs/services with ITIL service owner, CI owner, owning team/cost center and requester/approver relationships; TT/CMDB and Skywriter use the same team/service/cost-center references through contracts/projections.
- Managers can own multiple teams; teams order/approve artifacts on person/team/team-budget level. Team has budget/cost-center allocation; ownership fields are constrained references (not free text), showed in headers/filters/reports.
- **Cost/showback best practice:** start with showback/FinOps visibility (usage, rate cards, quotas/budgets, grouped by service/team/cost center/owner) before official chargeback. When internal charging is enabled, produce **monthly internal statements per cost center/team/service/budget owner**, not per-resource or per-user invoices; statements contain compute/storage (and later network/other metered) line items with drill-down to resources and allocations; teams can split/allocate shared service costs via explicit allocation rules. External customer invoicing belongs in the later minimal invoicing app, not Skywriter billing. For now Skywriter usage/cost UI is clearly labelled **Showback (metadata-only)** until finance billing/chargeback is enabled; no payment/tax/ERP engine in core.
- Work Plaza request pricing/cost summary remains authoritative for the request/approval; Skywriter showback/usage shows actual metered usage for owned/shared resources. Link them through resource/service/request references rather than duplicating pricing.

## 7. Approvals and bulk change UX

- Approvals are **per app** (no mandatory global approval inbox); the shared approval engine can back them.
- Skywriter gates actions that **add cost or destroy/misplace data**:
  - cost: VM create when not already approved through Work Plaza/catalogue, resize/scale, paid add-ons/storage/snapshots/volumes, quota/limit exceptions; Work Plaza service-request approval satisfies provisioning approval (no second Skywriter approval).
  - destructive/data-loss/security-impact: VM/volume/snapshot delete, host retire/reimage/replace/fence/unfence or maintenance with data risk, DR failover/failback/restore, bulk decommission; security-sensitive network/ACL changes may use four-eyes if configured.
  - routine non-destructive actions (start/stop/reboot/snapshot within quota) stay capability/context-gated, not always approval-gated.
- Approver roles in the app role pack map to managers/people managers/team leads (scope: owning team/cost center/service) and platform ops managers for platform resources; self-approval/four-eyes rules from shared approval engine. Eligible approver/assigned chain/reason visible; no dead-end approval rows; per-app approval inbox filters to actionable/near-actionable items.
- Bulk retire/decommission (e.g. 50 hosts/VMs) is one **change/decommission batch** with a parent approval, aggregate impact/cost summary, child operations and per-resource result table; not 50 individual approval rows.
- Leases/epoch/fencing locks live in Runtime diagnostics, never in human approval inbox.
- Skywriter audit page states scope/retention, supports actor/date/target/resource filters, links to Governance evidence where appropriate, and is permission-scoped; it is not a claim of immutable all-system audit.

## 8. Forms, tables, actions, naming and UI readiness

- Every internal ID/ref is a select/autocomplete with name + ID and explicit blank option; dependent lookups filter by parent/resource type; units sit next to values and derive from resource-type metadata; dates/times use datetime/UTC controls with help; validation hints/placeholders/help are mandatory for technical fields (CIDR/IP allocation, ACL group context, restore points/checksums/preconditions).
- Auto-derived values (image size/checksum, verification state) must either be filled by a trusted provider/inspector with pending/verified/failed states or clearly labelled operator/CI-supplied required metadata; never pretend core inspected a file.
- Lists/tables use shared Bootstrap Table/query contract; actions: primary inline + overflow dropdown, wrap/gap safely, no cut-off button clusters.
- Feature maturity rule: **no UI against non-existent backend** (no mock-only pages presented as real). Each backend slice implements and tests its paired UI using the real handler (local mock dev/demo fixtures allowed where they are the intended test backend, clearly labelled). Until then, hide or show a clearly labelled “not yet available/backend pending” capability state if needed — do not build pages calling absent endpoints.
- Settings split workspace vs platform; naming cleanup (Hypervisors/Physical servers, Hypervisor images, VM images) applied consistently in forms, nav, reports and docs.

## 9. Milestone/backlog sequencing decisions

- **Milestone 18 (new): UI overhaul design only.** Produces specs/IA/component contracts and maps backend slices to paired UI acceptance. No UI implementation in this milestone.
- **Milestone 16 (Skywriter backend):** title/scope updated to **backend + paired UI implementation** for each slice. Each issue implements the backend capability and the corresponding UI screens from milestone 18 design, tested together; no separate UI-only milestone against missing backend. Backend can proceed in parallel; design milestone does not block backend contract work and backend issues link their UI design dependencies.
- **Milestone 17 (framework):** generic UI runtime (#139) consumes the UI design patterns (role dashboard blocks, saved views, resource detail tabs, context-aware shell); Skywriter port (#143/#144) implements the target screen model using existing real/local-mock capabilities and leaves backend-dependent screens to milestone 16 pairs. Because Skywriter is the longest/complex app, framework core/runtime tests include a **Skywriter-shaped complex fixture** (platform+tenant objects, multi-level tree, team ownership/sharing, role slots, context/workflow/time attributes, query pushdown/cache, custom slots) before app ports; port order remains Sale Sail → Work Plaza first (quick proofs), then Skywriter with the fixture/design already proven, then Scope Crepe/Doc Drawer, Governance, Tiny Tickets.
- **Milestone 19 (new): Skywriter host lifecycle and configuration management.** Host-first controlled updates/config mgmt: selection/provider contract for external config-management executor (Ansible/AWX/SSH as leading candidate; secrets external), SSH trust bootstrap for KVM hosts and VMs via enrollment/cloud-init/host config without core interactive SSH, and controlled KVM host OS/package update lifecycle (maintenance windows, drain, rollout, rollback, approvals, drift/observed status). Guest day-2 desired configuration follows host-first updates; no new core dependencies. Monitoring remains external/handler-provided (e.g. monit/agent) with Skywriter consuming observed facts/alerts.

## 10. Design-only issue map (milestone 18)

| Issue | Design deliverable |
| --- | --- |
| **#153** Persona homes, app-centric IA and navigation spec | App-local shell/nav/object tree, persona home block defaults, no global search/search endpoints boundary, composable apps framing. |
| **#154** Skywriter cloud-management UI spec | Team workspace/My machines actions, platform/site/host/VM workspaces and tabs, naming, diagnostics separation, Work Plaza subscription inventory/drift boundary, settings split. |
| **#155** Role dashboards, saved views and app-local reports spec | Curated block definitions per persona/domain, role defaults + collapse/reactivate preferences, metrics (capacity/headroom health/drift, failed/stuck ops, pending approvals, cost/quota), no report builder/schedules, saved list views. |
| **#156** Ownership/team/CMDB/cost/showback and chargeback product spec | ITIL/CMDB-aligned ownership, team budgets/cost centers, Work Plaza request cost link, showback first and monthly internal statement model, scope of compute/storage charging, drift rules. |
| **#157** Approvals, bulk change, activity/audit and accountability UX spec | Per-app approval triggers (cost/destructive) and approver role mapping/four-eyes, no double approval for Work Plaza requests, batch decommission approval, human context, leases diagnostics, audit scope/filters. |
| **#158** Form/table/action/settings/feature-maturity UI standards spec | Autocomplete/select/units/datetime/help/validation, button/table patterns, image metadata verification states, settings split, backend-ready UI rule and paired testing standards. |
| **#159** Backend/UI slice map and paired acceptance plan | Map each milestone 16 issue #120–#132 (and #143/#144) to UI screens/actions, dependency ordering, local-mock/dev vs production labeling and acceptance test pairs. |

Milestone 19 issue map: **#160** config-management provider selection/contract (Ansible/AWX/SSH evaluation), **#161** SSH host/VM trust bootstrap and key lifecycle, **#162** controlled KVM host OS/package update lifecycle with maintenance/drain/rollback/drift.
