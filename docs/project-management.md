# Scope Crepe project delivery workspace plugin

Project delivery is a **tenant-configurable Tiny Tickets workspace plugin** (branded **Scope Crepe** in the topbar context on project routes). It keeps Tiny Tickets as the umbrella product while adding a project-local delivery workspace: projects, epics/work items, sprints, boards, project-local roadmap, live standup preparation and shared-screen ceremony facilitation.

## Plugin enablement and workspace integration

- `WorkspacePluginService` stores `enabled` plugin ids per tenant in `workspace_plugins.json`. Tenant administrators (or master administrators) toggle plugins from the tenant settings page (`PATCH /api/workspace/plugins/{id}`); `GET /api/workspace/plugins` lists availability.
- When disabled, project routes are blocked server-side (`403 plugin_disabled`), project metadata is omitted, the `Projects` nav entry is hidden, and front-end route guards reject project paths.
- Project pages show `Scope Crepe` in `.tt-topbar-context` via the module brand descriptor; all other routes keep the `Tiny Tickets` platform name.
- Existing tenants with project data but no explicit setting default to enabled; demo seeding explicitly enables the plugin.

## Navigation: app rail and swapped plugin sidebar (Option B)

Tiny Tickets uses a slim **application rail** plus a context sidebar that swaps per app:

- The rail always stays visible when at least one workspace plugin is enabled. It contains the **TT** Tiny Tickets icon and an icon for each enabled plugin (for example **SC** Scope Crepe). Clicking an app switches the whole sidebar; no plugin entries are mixed into the Tiny Tickets nav.
- On Tiny Tickets routes, the full Tiny Tickets sidebar/nav is shown as before. Tiny Tickets entries are hidden while a plugin route is active and are revealed by clicking the TT rail icon or using the "All projects" / app navigation links.
- On Scope Crepe routes, the entire sidebar is replaced with the Scope Crepe sidebar:
  - header with Scope Crepe brand, tenant name, plugin context and a primary **New project** button (like Tiny Tickets' **New incident**) that opens the create-project modal from any plugin page;
  - project selector/current project heading;
  - a proper vertical tree: **Project** -> Overview - Roadmap - Backlog & Epics - Sprints -> **Sprint** -> Items - Board -> **Ceremonies** -> Planning - Standup - Review - Retrospective (Kanban: Standup - Flow review - Retrospective; Waterfall: Standup - Phase gate - Lessons learned);
  - **Ceremony records** link (with record count) and an "Other projects" collapsible list with "All projects";
  - footer links for all projects and workspace plugin settings for admins.
- On mobile, the rail stays fixed, the sidebar becomes a drawer anchored beside it, and the topbar toggle opens/closes the plugin or Tiny Tickets sidebar.
- Project content pages no longer render a horizontal tree inside the page; project header/status/actions and the sidebar tree provide navigation. Work item detail breadcrumbs remain `Projects / Project / Sprint (or Backlog) / Epic / Item`.
- The topbar context brand `.tt-topbar-context` shows **Scope Crepe** on plugin routes and **Tiny Tickets** elsewhere. If the Scope Crepe plugin is disabled, its rail entry, sidebar/routes and metadata disappear.

## Roles, scoping and permissions

Project roles are dedicated and **must be project-scoped** for project-level access:

| Role | Permissions | Typical scope |
| --- | --- | --- |
| `project_manager` | `projects.view`, `projects.work`, `projects.ceremonies`, `projects.manage` | `project` (or tenant for portfolio oversight) |
| `project_product_owner` | `projects.view`, `projects.work`, `projects.ceremonies` | `project` |
| `project_coordinator` | `projects.view`, `projects.work`, `projects.ceremonies` | `project` |
| `project_member` | `projects.view`, `projects.work` | `project` |

- The former project `product_owner` role was renamed to `project_product_owner` to avoid colliding with the organization persona `product_owner`; only `tenant_administrator` and project roles carry `projects.*` permissions. `service_requester` no longer receives `projects.view`.
- `RoleAssignmentDTO` supports `scopeType=project` with `scopeId=<project id>`; user administration validates the project belongs to the tenant and the form renders the project selector.
- `ProjectAccessService` enforces scoped checks on every project API: tenant-wide project permission applies everywhere, project-scoped roles apply only to their project, and creation requires tenant-wide `projects.manage`. Lists/boards/backlogs/roadmaps/meta only expose projects visible to the actor.
- Project `memberIds`/`leadId` define team membership used by standups and ceremony context; project-scoped role assignments grant access.

## Project access management and directory mappings

- Project managers (`projects.manage`, including project managers granted through project ACLs) and tenant administrators can open **Access** from the project overview header (`GET/PATCH /api/projects/{id}/access`).
- Project ACLs are stored in tenant file `project_access.json` per project and map three principal types to the four project roles (`project_manager`, `project_product_owner`, `project_coordinator`, `project_member`):
  - **Users** - active tenant users by id;
  - **Tiny Tickets support groups** - active support groups; matching users inherit the mapped project role through their support-group membership;
  - **AD/LDAP directory groups** - a DN or CN string; matched case-insensitively against `UserDTO::$directoryGroups` captured at the user's last LDAP/AD sign-in/provisioning (full DN or CN comparison), so synced members receive project-scoped access without tenant-wide role changes.
- **Composition and inheritance:** ACL entries compose with existing Users-page project-scoped role assignments and tenant-wide oversight. Tenant administrators and master administrators retain break-glass escalation. Project roles inherit to all project work items, sprints, boards, ceremonies, ceremony records, insights, PRINCE2 governance and roadmap references; entries grant only the assigned project and never add tenant-wide project roles.
- **Enforcement:** `ProjectAccessService` consults ACLs in `can`, `accessibleProjectIds` and `isMember` in addition to scoped role assignments; project list/overview filtering, work/sprint/ceremony/PRINCE2 APIs and project admin actions all respect the same effective permissions.
- **Preview, validation and coverage:** Access responses include entry labels/effective flags, read-only Users-page direct assignments, per-user effective access preview (roles, sources, tenant-admin override and view/work/ceremony/manage grants), role/user/group options, audit events and coverage warnings when fewer than two active non-tenant-admin project managers are mapped. Updates validate active users/groups, allowed roles, directory-group strings, dedupe duplicates, cap at 200 entries, block archived projects and append `access_updated` audit events.
- **Lifecycle:** `project_access.json` is exported as `projectAccess` in tenant bundles, cloned/imported with project, user and support-group ids remapped (missing principals skipped safely, directory-group DN/CN strings preserved) and purged on tenant deletion. The verification project seeds user, support-group and directory-group ACL entries plus preview data. Users with ACL-only roles need no User-page assignment changes.

## Projects, work items, sprints and roadmap

Shared rules are unchanged from the ported delivery module: unique immutable uppercase project keys (2-10 chars), validated dates/capacity/WIP limits/statuses per methodology, epic/sub-task constraints, work item status validation, per-project hourly rate for the cost forecast, and read-only archived projects/items/completed sprints.

- **Portfolio (`#/projects`)** - filterable cards with progress, points, active sprint, forecast (using each project's hourly rate and currency) and quick links to the portfolio roadmap and delivery report.
- **Portfolio roadmap (`#/portfolio/roadmap`)** and **delivery report (`#/portfolio/report`)** are linked from Projects and the Scope Crepe portfolio sidebar without adding entries to the main Tiny Tickets sidebar. `#/roadmap` remains project-local and defaults to the first accessible project when `projectId` is omitted.
- **Overview (`#/projects/:id`)** - stats, active sprint, cost forecast, methodology/ceremonies, delivery views and a **Why this work exists** panel listing incidents/problems that point at the project. The cost forecast uses `hourlyRate` stored on the project when configured, otherwise the tenant/config default.
- **Backlog (`#/projects/:id/backlog`)**, **Board (`#/projects/:id/board`)** - epics, filters, forms, WIP limits, methodology status columns and permission-gated moves. Kanban WIP limits are configured per known work item status in the project form (selectable status key plus a whole-number limit 0-999; duplicate keys and unknown status IDs are rejected client- and server-side).
- **Work item detail (`#/work-items/:id`)** - planning fields, epic/parent/children, comments, timeline, breadcrumbs and quick links including ceremonies.
- **Roadmap (`#/roadmap?projectId=`)** - project-local roadmap view with breadcrumb, timeline bars, undated epics and scoped epic creation.

## Portfolio roadmap, dependencies and delivery reporting

### Portfolio roadmap and explicit dependencies

- **Project-local roadmap (`#/roadmap?projectId=...`)** renders one accessible project's epic timeline, progress, dates and dependency edges involving that project. When `projectId` is omitted the first accessible project is selected; switch projects from the filter or open **Portfolio roadmap** (`#/portfolio/roadmap`) for cross-project visibility.
- **Portfolio roadmap API:** `GET /api/projects/roadmap` filters with `projectId`, `type` (project methodology), `projectStatus` and `status` (epic work-item status). Invalid filter values return `422 validation_failed`. Responses include `projects` (matching filters), `availableProjects` (all accessible active projects for filter controls), `epics`, `range`, `filters`, `total` and `dependencies` edges `{from, to, crossProject, blocked}`. Visibility is enforced through `ProjectAccessService`; accessible-only projects and items are returned, with inaccessible cross-project targets omitted from rows and edges.
- **Dependencies on work items:** `WorkItemDTO::$dependsOnIds` persists an optional list of up to 20 target work-item ids (serialized as `dependsOnIds`, preserved through transfer/clone with id remapping, and cleaned up from every project when a target is deleted). The `work_item` form exposes `Depends on (blocked by)` using accessible `projectWorkItems`. Validation rejects self-links, missing/archived/inaccessible targets, lists over 20 and dependency cycles (including indirect cross-project cycles). Existing dependencies on targets outside the editor's project scope are preserved rather than silently dropped.
- **Hydration and blocked state:** work-item list/detail responses include accessible `dependsOnIds`, `dependsOn` reference rows, `dependencyBlocked` (unresolved dependency on a non-done item) and detail `dependents`. Roadmap epic rows repeat `dependsOn`, `dependencyBlocked`, `dependentCount` and the dependency view table. Dependencies are display/reporting links only; there is no scheduling engine or automatic date propagation.
- **UI:** portfolio roadmap filters by project, methodology, project status and epic status, highlights cross-project links and unresolved blockers, shows an accessible dependency table, and supports creating epics in an accessible project.

### Delivery reporting rollup

- **API:** `GET /api/projects/report` (`ProjectService::portfolioReport`) accepts `projectId`, `type` and `status` (plus `includeArchived` or `status=archived`) with the same permission checks and `422` validation. It returns per-project rollups under `projects`, available filter projects, `totals` and `currencyTotals`.
- **Per-project rollup:** project/type/status/currency/rate metadata, progress and item counts, story points, total/completed/remaining hours, forecast vs completed vs remaining cost and hourly rate, ceremony record counts with decision/action/open-action totals and recent records, PRINCE2 summary (management products, decisions, pending decisions, high risks, open issues), linked incident/problem risks and blockers, and unresolved dependency blocked-item count.
- **Currency safety:** monetary totals are grouped by project currency in `currencyTotals` (`forecastCost`, `completedCost`, `remainingCost`, hours and project count per currency). Costs are never summed across different currencies; non-monetary totals aggregate across accessible projects.
- **Ceremony/decision data:** completed ceremony sessions are aggregated directly for records, decision-log entries and action items; `Prince2Service::reportSummary()` supplies PRINCE2 product/decision/risk/issue counts for projects with the governance overlay.
- **UI:** `#/portfolio/report` renders summary cards including one forecast card per currency, filter controls, per-project report cards with links to overview/roadmap/records, a Print action, JSON export and CSV export (one row per project with all rollup fields). It uses the portfolio sidebar and accessible project metadata only.

## Live standup preparation and facilitation

`#/projects/:id/standup` is a **live-meeting preparation tool**, not an offline update form:

- Each participant saves **private preparation notes** (`POST /api/projects/{id}/standup`) for a dated standup (`yesterday`, `today`, `blockers`). The board response only returns the caller's own notes; other members' note content is never exposed.
- The team decides the **speaking order** (`POST /api/projects/{id}/standup/order`), editable by any project participant: adopt suggested order (lead, members, note authors), add/remove speakers and move speakers up/down. Suggested order is returned when no order is set yet.
- A shared-screen facilitator panel (`POST /api/projects/{id}/standup/session` with `start`, `advance`/`next`, `back`/`previous`, `select`, `settings`, `close`) shows the current speaker's notes, the next speaker and a configurable pace timer (`timerSeconds`, 15-3600). Only the current speaker's notes are returned as `currentNotes` once their turn starts; team preparation status only exposes prepared/not prepared flags.
- Sessions persist in `standup_sessions.json`; notes persist in `standups.json`.

## Methodology-driven ceremony panels and immutable ceremony records

`#/projects/:id/ceremonies` is a single-facilitator / shared-screen panel. Ceremony definitions and steps are configured per methodology in `config/itsm/projects.json` under `ceremonyDefinitions` (each definition lists `projectTypes`, `defaultMinutes` and ordered `steps` with kind `discussion`, `notes`, `checklist`, `vote`, `estimate` or `decision`).

- **Scrum**: Sprint planning (goal, refine/estimate items, confidence vote, commit checklist, decisions), Daily standup, Sprint review (increment checklist, feedback, backlog changes, retro input), Retrospective (stage, sprint items/data checklist, well, improve, actions/owners, documentation/notes).
- **Kanban**: Standup, Flow review, Retrospective.
- **Waterfall / PRINCE2-style**: Standup, Phase gate / stage review (deliverables and tolerance checklist, readiness vote, exceptions, gate decision, handover notes), Lessons learned (items/deliverables checklist, well, improve, actions, documentation).

Session API: `GET /api/projects/{id}/ceremonies?ceremonyId=&sprintId=&contextId=` returns the project's definitions, selected definition, open or latest completed session, scoped items, sprints and users. `POST /api/projects/{id}/ceremonies/{ceremonyId}` supports `start`, `reset`, `goTo`, `next`, `previous`, `saveState` (notes/checklist/vote/decision/parkingLot), `addDecision`, `commitItem`, `addActionItem`, `promoteActionItem`, `saveSummary`, `complete` and `settings`.

### Ceremony records (artifacts)

- **Immutable snapshot on completion.** When a session is completed (`complete` or finishing the last step), it becomes a read-only record with a snapshot of the ceremony definition/steps, notes, checklists, votes, decisions, refined items, action items, summary, facilitator, sprint/context and timestamps. Completed records reject further edits with `409 ceremony_record_locked`.
- **History, not overwrite.** Starting a new session in the same project/ceremony/context creates a new record id and leaves previous completed records intact. The ceremony panel shows the latest completed record read-only with a **Start new session** action.
- **Records page.** `#/projects/:id/ceremonies/records` lists completed records with sprint filtering and opens a read-only artifact view: summary, each configured step with notes/checklist/vote/decision/estimates, decision log, refined items and action items. Artifacts can be printed or exported as JSON/Markdown (`GET /api/projects/{id}/ceremonies/records`, `GET /api/projects/{id}/ceremonies/records/{recordId}`).
- **Surfaced in context.** Project overview shows recent ceremony records with count (`ProjectService::show` -> `recentCeremonyRecords`/`ceremonyRecordCount`); sprint review links all ceremony records for that sprint (`SprintService::review` -> `ceremonyRecords`); project/sidebar tree links directly to the records page.
- **Action items.** The panel captures structured action items with text, owner, due date and open/promoted status. A **Create work item** action promotes an item into the project backlog with assignee/due date and links the created reference back on the artifact and decision log; completing a record preserves actions for follow-up.
- **Planning interactions** still refine one-liners into sprint-ready work items via `commitItem` (persisted on the item and recorded in `refinedItems`/decision log), while the panel records step estimates.
- **Retrospective** records combine configurable checklist steps, the sprint items in scope, notes, action items and summary/documentation; sprint review and retrospective records are linked from the sprint review page.

## Delivery history, charts and forecasts

Scope Crepe compacts project delivery history into tenant file `project_history.json` (`JsonProjectHistoryRepository`) with two bounded structures:

- **History events** (`DeliveryHistoryEventDTO`): structured `work_item_created`, `work_item_updated`, `status_changed`, `work_item_deleted`, `sprint_started` and `sprint_completed` records with project/sprint/work-item references, previous and new status, points, hours and points delta. `WorkItemService` and `SprintService` append events after mutations without changing request/business behaviour.
- **Daily snapshots** (`DeliverySnapshotDTO`): project-scope and per-sprint rollups recording remaining/completed/total points and hours, item/completed counts, capacity, blocked-item count, scope and recorded date. Blocked items are work items carrying a `blocked`, `blocked:*`, `blocked-*` or `impediment` label. Snapshots are upserted on work-item changes and sprint start/completion; completed-sprint snapshots are preserved once captured.

### APIs

- `GET /api/projects/{id}/forecast-series?from=&to=&interval=day|week` returns a bounded project series (`series` with `remainingPoints`, `completedPoints`, `totalPoints`, hours, counts, capacity, `scopeAddedPoints`, `scopeRemovedPoints`, `scopeChangePoints`, `source`), `scopeChanges` events, `velocity`, `projection` and `cost`. Defaults to the last 30 days; day ranges are capped at 180 days and week ranges at 730 days. Invalid dates, backwards ranges, intervals or over-long ranges return `422 validation_failed`.
- `GET /api/sprints/{id}/burndown?from=&to=&interval=day|week` returns the sprint summary, daily series with `idealRemainingPoints` and `capacityRemainingPoints`, scope-change markers (`scopeChanges`/`events`), summary totals and sprint cost. Defaults to the sprint start/end dates; ranges are capped at 366 days for day intervals (730 for week).
- Both endpoints require project view permission; project-scoped roles and tenant isolation apply. The existing `GET /api/projects/{id}/forecast` response remains compatible.

### Velocity, completion range and cost projection

- **Velocity** uses completed sprints (persisted `sprint_completed` metrics when present, otherwise derived from current sprint items): committed/completed points and hours, variance, completion percentage, rolling average (last 3 sprints), trend (`up`/`down`/`flat`/`insufficient_history`) and a remaining-sprints forecast (with fewer than two completed sprints the trend is `insufficient_history`, and the velocity accessible before any completion is null).
- **Completion projection** uses the average completed points per sprint, optimistic/pessimistic velocities from completed sprints, and the project sprint length. It returns a date range (`rangeStartDate`/`rangeEndDate`), expected date, confidence (`low`/`medium`/`high` or `insufficient`) and target comparison (`on_track`/`at_risk`/`unknown`, `bufferDays`, `rangeMeetsTarget`) against the project `targetDate`. Empty projects with no items and no completed sprints, or projects with no positive velocity history, return `insufficientHistory=true` with null projection dates instead of fabricated dates.
- **Cost projection** respects the project `hourlyRate` (falling back to `costForecast.hourlyRate`) and carries a `cost.unit` from `costForecast.unit` (default `currency`) plus quoted currency so abstract token/unit costing can replace currency through configuration. It reports completed cost to date, remaining forecast, projected cost at completion, target-date cost comparison and a `cost.series` separating `actual` rows from `forecast` (expected/low/high) rows. Costs remain in the project's configured currency model with no token-to-currency conversion.
- **Fallback for existing projects:** if no persisted snapshots exist (for example pre-feature data), the series is derived best-effort from current non-archived items using `createdAt`/`completedAt` and current status (`historyMode=derived`, `source=derived`, `derivedDays` count). Existing histories with snapshots use persisted values, carry forward the last snapshot across gaps, and fill dates before the first snapshot with the same derived fallback. The response includes `fallbackNote` documenting this behaviour.

### UI

- Project overview (`#/projects/:id`) fetches the project forecast series and renders a **Delivery insights & projections** card with range/interval controls, projected completion range, velocity, target comparison and cost summary, a dependency-free SVG project burn-up chart with scope-change markers, a velocity bar chart, and a cost projection line chart. Every chart includes a `<details>` table fallback using the same data.
- Sprint review (`#/sprints/:id/review`) renders a **Sprint burndown** card with range controls, remaining/effort/blocked/cost cards, an SVG actual-vs-ideal remaining chart with a capacity line and scope-change markers, and an accessible table fallback.
- Charts use the local SVG helper (`public/assets/js/ui/delivery-charts.js`) with no vendor/CDN chart bundle. Insufficient-history states show an alert or empty block with the server message instead of forecasting dates or drawing fabricated lines, and chart fetch failures show a non-blocking message in place of the card body.

## PRINCE2 v7 governance overlay

Projects can enable a tailorable PRINCE2 v7 governance overlay (`governanceFramework: prince2`) on top of Scrum, Kanban or Waterfall delivery. The selected methodology continues to drive sprints, boards, standups, work items and ceremony records; PRINCE2 adds project-board/management roles mapped to tenant users, tailoring principles/size/environment, six tolerances (time, cost, scope, quality, risk, benefit) with live warn/exceeded escalation status, management products and reports, quality/risk/issue/change/lessons/benefit registers, seven process ceremonies available alongside delivery ceremonies, and immutable stage-gate/board/exception decisions with tolerance snapshots and audit history. See [`docs/prince2.md`](prince2.md) for the full model, permissions, APIs, UI and demo fixture.

## One-way ITSM pointers

Incidents (`TicketDTO`) and problems (`ProblemDTO`) carry optional `projectId` and `workItemId` fields pointing at the delivery work explaining why it exists. Validation checks the project/work item exist in the tenant and that the work item belongs to the project (a supplied work item can infer the project; clearing the project clears the item). Form fields are available in `ticket_create`, `ticket_update` and `problem` forms using scoped `projects`/`projectWorkItems` metadata. `ProjectService::show` composes reverse `linkedIncidents`/`linkedProblems` lists for the overview's **Why this work exists** panel. Projects never store ticket ids and there is no project->ITSM write coupling.

## Configuration, forms, data and lifecycle

- `config/itsm/projects.json` - project types/capabilities/statuses, work item types/statuses, waterfall phases, sprint statuses, planning techniques, checklists/prompts, definition of done, supported project `currencies` (GBP, EUR, USD, CNY/RMB, JPY, CHF, AUD, CAD, INR, SGD, NZD, SEK, NOK, DKK, PLN, ZAR, BRL, MXN, AED), global cost-forecast defaults (`costForecast`: unit, default currency (installation default `EUR`), hourly rate, hours per point, note), `prince2` governance metadata (principles, tailoring sizes/environments, roles, product types/statuses, register types/statuses, tolerances, processes) and `ceremonyDefinitions` (delivery ceremonies plus PRINCE2 process ceremonies gated by `governanceFramework`). Each project can override the blended hourly rate (`hourlyRate`, optional 0-1,000,000) and cost currency (`currency`, optional 3-letter code; RMB normalises to CNY; empty falls back to the installation `costForecast.currency`). Both are stored on the project, included in export/clone and applied across project forecasts, delivery insight charts/cost series, sprint burndown costs, portfolio forecasts and PRINCE2 cost tolerances/escalations. `GET /api/projects/{id}/forecast`, `GET /api/projects/{id}/forecast-series`, `GET /api/sprints/{id}/burndown` and project list/detail responses include the effective `currency`/`effectiveCurrency`, `hourlyRate` and recalculated forecast costs.
- Forms: `config/forms/{project,work_item,sprint,standup}.json`. The project form includes an optional `hourlyRate` field with a currency-unit input group (help text explains the tenant fallback), a `currency` selector sourced from `projectCurrencies` (empty uses the installation default) and a `governanceFramework` select (`standard` or `prince2` overlay). The project form's `wipLimits` field is a `key-value` field with `keyOptionsSource: "workItemStatuses"` and numeric value validation, so controlled status identifiers come from metadata rather than free text. The work-item form includes the optional `dependsOnIds` dependency selector sourced from accessible `projectWorkItems`.
- Metadata from `ProjectModule::contributeMeta` is gated by plugin enablement and filtered to project-visible data: project catalogs, users, epics/parent items/sprints, projects and projectWorkItems.
- Tenant files: `workspace_plugins.json`, `projects.json`, `work_items.json`, `sprints.json`, `project_history.json` (history events and bounded project/sprint daily snapshots), `prince2_governance.json` (PRINCE2 tailoring, roles, tolerances, products, registers, decisions and events), `standups.json`, `standup_sessions.json`, `ceremony_sessions.json` (in-progress sessions plus completed immutable records with definition snapshots and action items).
- Transfer/export/import/clone includes projects, sprints, work items, `projectHistory` events/snapshots and `prince2Governance` in blueprints and standups/sessions/ceremony records (including action items and snapshot fields) in full bundles, remapping project/work item/sprint/user/workflow references and project-scoped role assignments. Tenant deletion purges all project plugin files, including `project_history.json` and `prince2_governance.json`.
- Demo seeding enables the plugin and creates a Scrum portal project (`NSP`) plus a standing **Feature verification project** (`VER`) covering all work item types/statuses/priorities, two earlier completed sprints plus the active/planned sprints, standup, ceremony records/sessions and incident/problem pointers. The verification project seeds persisted demo project snapshots and completed/active sprint burndown snapshots (including a mid-sprint scope-change marker and a blocked item) so burn-up, velocity, target comparison, cost projection and burndown charts are manually testable, and enables the PRINCE2 v7 governance overlay with tailored roles, tolerance baselines, PID/business case/highlight products, risk/quality/issue/benefit registers, an approved stage gate and a pending exception decision. New Scope Crepe features should add their manual-test fixtures to the verification project.
