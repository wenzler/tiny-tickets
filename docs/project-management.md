# Scope Crepe project delivery workspace plugin

Project delivery is a **tenant-configurable Tiny Tickets workspace plugin** (branded **Scope Crepe** in the topbar context on project routes). It keeps Tiny Tickets as the umbrella product while adding a project-local delivery workspace: projects, epics/work items, sprints, boards, project-local roadmap, live standup preparation and shared-screen ceremony facilitation.

## Plugin enablement and workspace integration

- `WorkspacePluginService` stores `enabled` plugin ids per tenant in `workspace_plugins.json`. Tenant administrators (or master administrators) toggle plugins from the tenant settings page (`PATCH /api/workspace/plugins/{id}`); `GET /api/workspace/plugins` lists availability.
- When disabled, project routes are blocked server-side (`403 plugin_disabled`), project metadata is omitted, the `Projects` nav entry is hidden, and front-end route guards reject project paths.
- Project pages show `Scope Crepe` in `.tt-topbar-context` via the module brand descriptor; all other routes keep the `Tiny Tickets` platform name.
- Existing tenants with project data but no explicit setting default to enabled; demo seeding explicitly enables the plugin.

## Navigation: project-local secondary tree

The main workspace sidebar only has **Projects**. Inside each project a secondary navigation tree is rendered from `projectTreeHtml`:

- **Project**: Overview, Roadmap (project-filtered `#/roadmap?projectId=`), Backlog & Epics, Sprints (Scrum).
- **Sprint** (when a sprint context exists): Items, Board.
- **Ceremonies** (methodology-specific): Scrum shows Planning, Standup, Review, Retrospective; Kanban shows Standup, Flow review, Retrospective; Waterfall shows Standup, Phase gate, Lessons learned.

Work item detail breadcrumbs follow `Projects / Project / Sprint (or Backlog) / Epic / Item`. Sprints, boards and planning pass the active sprint into the tree; ceremony pages pass the selected ceremony and sprint.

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

Shared rules are unchanged from the ported delivery module: unique immutable uppercase project keys (2–10 chars), validated dates/capacity/WIP limits/statuses per methodology, epic/sub-task constraints, work item status validation, forecast stub, and read-only archived projects/items/completed sprints.

- **Portfolio (`#/projects`)** – filterable cards with progress, points, active sprint, forecast and quick links.
- **Overview (`#/projects/:id`)** – stats, active sprint, cost forecast, methodology/ceremonies, delivery views and a **Why this work exists** panel listing incidents/problems that point at the project.
- **Backlog (`#/projects/:id/backlog`)**, **Board (`#/projects/:id/board`)** – epics, filters, forms, WIP limits, methodology status columns and permission-gated moves. Kanban WIP limits are configured per known work item status in the project form (selectable status key plus a whole-number limit 0–999; duplicate keys and unknown status IDs are rejected client- and server-side).
- **Work item detail (`#/work-items/:id`)** – planning fields, epic/parent/children, comments, timeline, breadcrumbs and quick links including ceremonies.
- **Roadmap (`#/roadmap?projectId=`)** – project-local roadmap view with breadcrumb, timeline bars, undated epics and scoped epic creation.

## Live standup preparation and facilitation

`#/projects/:id/standup` is a **live-meeting preparation tool**, not an offline update form:

- Each participant saves **private preparation notes** (`POST /api/projects/{id}/standup`) for a dated standup (`yesterday`, `today`, `blockers`). The board response only returns the caller's own notes; other members' note content is never exposed.
- The team decides the **speaking order** (`POST /api/projects/{id}/standup/order`), editable by any project participant: adopt suggested order (lead, members, note authors), add/remove speakers and move speakers up/down. Suggested order is returned when no order is set yet.
- A shared-screen facilitator panel (`POST /api/projects/{id}/standup/session` with `start`, `advance`/`next`, `back`/`previous`, `select`, `settings`, `close`) shows the current speaker's notes, the next speaker and a configurable pace timer (`timerSeconds`, 15–3600). Only the current speaker's notes are returned as `currentNotes` once their turn starts; team preparation status only exposes prepared/not prepared flags.
- Sessions persist in `standup_sessions.json`; notes persist in `standups.json`.

## Methodology-driven ceremony panels

`#/projects/:id/ceremonies` is a single-facilitator / shared-screen panel. Ceremony definitions and steps are configured per methodology in `config/itsm/projects.json` under `ceremonyDefinitions` (each definition lists `projectTypes`, `defaultMinutes` and ordered `steps` with kind `discussion`, `notes`, `checklist`, `vote`, `estimate` or `decision`).

- **Scrum**: Sprint planning (goal, refine/estimate items, confidence vote, commit checklist, decisions), Daily standup, Sprint review (increment checklist, feedback, backlog changes, retro input), Retrospective (stage, sprint items/data checklist, well, improve, actions/owners, documentation/notes).
- **Kanban**: Standup, Flow review, Retrospective.
- **Waterfall / PRINCE2-style**: Standup, Phase gate / stage review (deliverables and tolerance checklist, readiness vote, exceptions, gate decision, handover notes), Lessons learned (items/deliverables checklist, well, improve, actions, documentation).

Session API: `GET /api/projects/{id}/ceremonies?ceremonyId=&sprintId=&contextId=` returns the project's definitions, selected definition, persisted session, scoped items and sprints. `POST /api/projects/{id}/ceremonies/{ceremonyId}` supports `start`, `reset`, `goTo`, `next`, `previous`, `saveState` (notes/checklist/vote/decision/parkingLot), `addDecision`, `commitItem`, `saveSummary`, `complete` and `settings`.

- Sessions persist in `ceremony_sessions.json` keyed by project + ceremony + context (sprint id or date) with step states, decision log, summary, facilitator, timer and timestamps.
- **Planning interactions** use `commitItem` to refine a one-liner into a sprint-ready work item and persist title, description/one-liner, acceptance criteria, story points/estimate or sprint assignment through `WorkItemService`; the refinement is logged in the decision log and step estimates.
- **Retrospective** combines configurable checklist steps, the sprint/project items list, notes and summary/documentation for the session.
- Sprint planning links into the planning ceremony panel; the old client-local Hands of Five widget was replaced by persisted session votes. Sprint review links to both review and retrospective panels.

## One-way ITSM pointers

Incidents (`TicketDTO`) and problems (`ProblemDTO`) carry optional `projectId` and `workItemId` fields pointing at the delivery work explaining why it exists. Validation checks the project/work item exist in the tenant and that the work item belongs to the project (a supplied work item can infer the project; clearing the project clears the item). Form fields are available in `ticket_create`, `ticket_update` and `problem` forms using scoped `projects`/`projectWorkItems` metadata. `ProjectService::show` composes reverse `linkedIncidents`/`linkedProblems` lists for the overview's **Why this work exists** panel. Projects never store ticket ids and there is no project→ITSM write coupling.

## Configuration, forms, data and lifecycle

- `config/itsm/projects.json` – project types/capabilities/statuses, work item types/statuses, waterfall phases, sprint statuses, planning techniques, checklists/prompts, definition of done, cost forecast and `ceremonyDefinitions`.
- Forms: `config/forms/{project,work_item,sprint,standup}.json`. The project form's `wipLimits` field is a `key-value` field with `keyOptionsSource: "workItemStatuses"` and numeric value validation, so controlled status identifiers come from metadata rather than free text.
- Metadata from `ProjectModule::contributeMeta` is gated by plugin enablement and filtered to project-visible data: project catalogs, users, epics/parent items/sprints, projects and projectWorkItems.
- Tenant files: `workspace_plugins.json`, `projects.json`, `work_items.json`, `sprints.json`, `standups.json`, `standup_sessions.json`, `ceremony_sessions.json`.
- Transfer/export/import/clone includes projects, sprints and work items in blueprints and standups/sessions/ceremony sessions in full bundles, remapping project/work item/sprint/user references and project-scoped role assignments. Tenant deletion purges all project plugin files.
- Demo seeding enables the plugin and creates a Scrum portal project with epics/stories, an active sprint, a dated standup session and incident/problem pointers.
