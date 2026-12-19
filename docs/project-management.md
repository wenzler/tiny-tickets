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
  - a proper vertical tree: **Project** → Overview · Roadmap · Backlog & Epics · Sprints → **Sprint** → Items · Board → **Ceremonies** → Planning · Standup · Review · Retrospective (Kanban: Standup · Flow review · Retrospective; Waterfall: Standup · Phase gate · Lessons learned);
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

## Projects, work items, sprints and roadmap

Shared rules are unchanged from the ported delivery module: unique immutable uppercase project keys (2–10 chars), validated dates/capacity/WIP limits/statuses per methodology, epic/sub-task constraints, work item status validation, per-project hourly rate for the cost forecast, and read-only archived projects/items/completed sprints.

- **Portfolio (`#/projects`)** – filterable cards with progress, points, active sprint, forecast (using each project's hourly rate) and quick links.
- **Overview (`#/projects/:id`)** – stats, active sprint, cost forecast, methodology/ceremonies, delivery views and a **Why this work exists** panel listing incidents/problems that point at the project. The cost forecast uses `hourlyRate` stored on the project when configured, otherwise the tenant/config default.
- **Backlog (`#/projects/:id/backlog`)**, **Board (`#/projects/:id/board`)** – epics, filters, forms, WIP limits, methodology status columns and permission-gated moves. Kanban WIP limits are configured per known work item status in the project form (selectable status key plus a whole-number limit 0–999; duplicate keys and unknown status IDs are rejected client- and server-side).
- **Work item detail (`#/work-items/:id`)** – planning fields, epic/parent/children, comments, timeline, breadcrumbs and quick links including ceremonies.
- **Roadmap (`#/roadmap?projectId=`)** – project-local roadmap view with breadcrumb, timeline bars, undated epics and scoped epic creation.

## Live standup preparation and facilitation

`#/projects/:id/standup` is a **live-meeting preparation tool**, not an offline update form:

- Each participant saves **private preparation notes** (`POST /api/projects/{id}/standup`) for a dated standup (`yesterday`, `today`, `blockers`). The board response only returns the caller's own notes; other members' note content is never exposed.
- The team decides the **speaking order** (`POST /api/projects/{id}/standup/order`), editable by any project participant: adopt suggested order (lead, members, note authors), add/remove speakers and move speakers up/down. Suggested order is returned when no order is set yet.
- A shared-screen facilitator panel (`POST /api/projects/{id}/standup/session` with `start`, `advance`/`next`, `back`/`previous`, `select`, `settings`, `close`) shows the current speaker's notes, the next speaker and a configurable pace timer (`timerSeconds`, 15–3600). Only the current speaker's notes are returned as `currentNotes` once their turn starts; team preparation status only exposes prepared/not prepared flags.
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
- **Surfaced in context.** Project overview shows recent ceremony records with count (`ProjectService::show` → `recentCeremonyRecords`/`ceremonyRecordCount`); sprint review links all ceremony records for that sprint (`SprintService::review` → `ceremonyRecords`); project/sidebar tree links directly to the records page.
- **Action items.** The panel captures structured action items with text, owner, due date and open/promoted status. A **Create work item** action promotes an item into the project backlog with assignee/due date and links the created reference back on the artifact and decision log; completing a record preserves actions for follow-up.
- **Planning interactions** still refine one-liners into sprint-ready work items via `commitItem` (persisted on the item and recorded in `refinedItems`/decision log), while the panel records step estimates.
- **Retrospective** records combine configurable checklist steps, the sprint items in scope, notes, action items and summary/documentation; sprint review and retrospective records are linked from the sprint review page.

## One-way ITSM pointers

Incidents (`TicketDTO`) and problems (`ProblemDTO`) carry optional `projectId` and `workItemId` fields pointing at the delivery work explaining why it exists. Validation checks the project/work item exist in the tenant and that the work item belongs to the project (a supplied work item can infer the project; clearing the project clears the item). Form fields are available in `ticket_create`, `ticket_update` and `problem` forms using scoped `projects`/`projectWorkItems` metadata. `ProjectService::show` composes reverse `linkedIncidents`/`linkedProblems` lists for the overview's **Why this work exists** panel. Projects never store ticket ids and there is no project→ITSM write coupling.

## Configuration, forms, data and lifecycle

- `config/itsm/projects.json` – project types/capabilities/statuses, work item types/statuses, waterfall phases, sprint statuses, planning techniques, checklists/prompts, definition of done, global cost-forecast defaults (`costForecast`: currency, hourly rate, hours per point, note) and `ceremonyDefinitions`. Each project can override the blended hourly rate at creation/edit through `hourlyRate` (optional, 0–1,000,000, stored on the project and preserved through transfer/clone); empty falls back to the config default. `GET /api/projects/{id}/forecast` and project list/detail responses include the effective `hourlyRate` and recalculated forecast costs.
- Forms: `config/forms/{project,work_item,sprint,standup}.json`. The project form includes an optional `hourlyRate` field (help text explains the tenant fallback). The project form's `wipLimits` field is a `key-value` field with `keyOptionsSource: "workItemStatuses"` and numeric value validation, so controlled status identifiers come from metadata rather than free text.
- Metadata from `ProjectModule::contributeMeta` is gated by plugin enablement and filtered to project-visible data: project catalogs, users, epics/parent items/sprints, projects and projectWorkItems.
- Tenant files: `workspace_plugins.json`, `projects.json`, `work_items.json`, `sprints.json`, `standups.json`, `standup_sessions.json`, `ceremony_sessions.json` (in-progress sessions plus completed immutable records with definition snapshots and action items).
- Transfer/export/import/clone includes projects, sprints and work items in blueprints and standups/sessions/ceremony records (including action items and snapshot fields) in full bundles, remapping project/work item/sprint/user references and project-scoped role assignments. Tenant deletion purges all project plugin files.
- Demo seeding enables the plugin and creates a Scrum portal project (`NSP`) plus a standing **Feature verification project** (`VER`) covering all work item types/statuses/priorities, completed/planned/active sprints, standup, ceremony records/sessions and incident/problem pointers. New Scope Crepe features should add their manual-test fixtures to the verification project.
