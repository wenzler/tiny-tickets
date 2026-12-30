# Scope Crepe - PRINCE2 v7 governance overlay

Scope Crepe supports **PRINCE2 v7 as a tailorable governance overlay** on any delivery methodology. A project chooses `governanceFramework = "prince2"` while keeping `type = "scrum" | "kanban" | "waterfall"`, so sprints, boards, standups, work items, roadmaps and existing ceremony records continue to work unchanged. Projects without the overlay keep `governanceFramework = "standard"` and all existing behavior and ceremony visibility.

## Configuration and tailoring

- `config/forms/project.json` exposes **Governance framework** (`standard` or `prince2` overlay) on project create/edit.
- `ProjectDTO` persists `governanceFramework` in `projects.json`, and `ProjectService` validates it, exposes `governanceFramework` / `prince2Governance` on project responses and preserves it through tenant transfer/clone.
- `config/itsm/projects.json` holds the PRINCE2 metadata under `prince2`: the seven PRINCE2 principles, tailoring sizes and environments, role definitions with responsibilities, product types, product statuses, register types, register statuses, priorities, decision types, tolerance definitions and process-to-ceremony mappings.
- PRINCE2 stories/projects expose a **Tailoring and principles** panel with size, environment, notes and principle adoption. Only the project manager/tenant administrator (`projects.manage`) can change tailoring, roles and tolerances. Archived projects are read-only.

## Roles and separation of duties

`prince2_governance.json` maps the PRINCE2 roles to tenant users (or leaves them unassigned). Each role maps to a framework contextual role slot in `ScopeCrepeAppModel` (`app:scope_crepe:slot.<role>` with eligibility requiring `governance_framework=prince2` and a non-archived project, max occupancy 1, incompatibilities such as executive/project manager/project assurance separation, and decision rights such as `prince2.board.decide`, `prince2.govern`, `prince2.manage`, `prince2.assure` and `prince2.deliver`). `ScopeCrepeContextProvider` supplies assigned PRINCE2 roles/board roles, stage, tailoring size and tolerance status to evaluation context. Board decisions use slot decision rights through `Prince2Service`/`RoleSlotService`; combining compatible roles such as executive and change authority on one user remains allowed, while incompatible assignments return `422 validation_failed` on `roles.*`:

| Role | Board? | Typical responsibilities |
| --- | --- | --- |
| `executive` | Yes | Owns business case and mandate, chairs board decisions and exceptions |
| `senior_user` | Yes | Represents users, signs off product acceptance and benefits |
| `senior_supplier` | Yes | Represents delivery capability, supplier viability and quality |
| `project_manager` | No | Plans stages, prepares management products/reports, maintains registers |
| `team_manager` | No | Delivers products and reports progress/issues |
| `project_assurance` | No | Reviews governance, business case, risks and tolerances independently |
| `change_authority` | Yes | Optional delegate deciding changes within tolerance |

- Project managers/coordinators (`projects.work`) can maintain management products and registers; project managers (`projects.manage`) configure tailoring, roles and tolerances.
- Project board roles (executive, senior user, senior supplier, optional change authority) can decide pending stage gates, board decisions, exceptions and tolerance-exceeded requests through their contextual slot decision rights.
- Within-tolerance stage gates/board decisions can be decided by a user with project manage permission. **Exception decisions and any decision with an exceeded tolerance require an assigned project board role**, so the project manager cannot self-approve an escalation unless also assigned to a board role.
- All governance APIs require project view permission, verify the project has PRINCE2 enabled (`409 prince2_not_enabled` otherwise), block archived projects and are tenant/project isolated.

## Management products and registers

Management products cover project brief/PID, business case, project/stage/team plans, product descriptions, product breakdown structures, highlight reports, exception reports/plans, end-stage reports, end-project reports and benefits/outcome tracking. Each product records type, status (`draft`, `in_review`, `approved`, `baselined`, `closed`), owner, stage/milestone, due date, content, version, approval metadata, event history and links to project work items/sprints/incidents/other products. Updates increment `version`; approved/baselined items capture approver/time; closed products are locked (`409 prince2_product_closed`); products linked from registers or other products cannot be deleted until unlinked (`409 prince2_product_in_use`).

Registers cover quality, risk, issue, change, lessons and benefit/outcome entries with auto-generated references such as `P2-RISK-0001`, status, priority, severity/likelihood, owner, due date, planned/actual values, event history and links to project work items/sprints, incidents, changes, releases and management products. Risk/quality/benefit register entries feed the corresponding tolerance status calculations.

## Tolerances and escalation

Each project stores thresholds and optional baselines for six PRINCE2 tolerances:

- **Time** - expected completion slippage beyond `targetDate` in days.
- **Cost** - forecast projected cost above the cost baseline, expressed in the project's configured currency (or the installation default).
- **Scope** - current total story points above the scope baseline.
- **Quality** - open quality register entries.
- **Risk** - open high/critical risk register entries.
- **Benefit** - benefit register shortfall percentage against planned values.

Each status is computed live from the project forecast series and registers: `within`, `warning` (at or above 80% of threshold) or `exceeded` (actual above threshold). Exceeded tolerances appear in the workspace `escalations` list and a danger alert; new exception decisions capture the current tolerance snapshot and `toleranceStatus` (`exceeded` or `within`).

## Processes as ceremonies and board decisions

- Seven process definitions map to ceremony definitions in `config/itsm/projects.json` with `governanceFramework: "prince2"`: starting up, directing, initiating, controlling a stage, managing product delivery, managing stage boundaries and closing a project. They appear alongside the delivery approach ceremonies only on PRINCE2 projects (`ProjectCatalog::ceremoniesFor($type, $governanceFramework)`), and complete through the existing ceremony service into immutable ceremony records with snapshots, notes, decisions and action items.
- Decisions accept `stage_gate`, `board_decision` and `exception` types. Proposing captures a snapshot of tailoring, roles, tolerances and product/register counts. Deciding (`approve`, `reject`, `defer`) records rationale, decider/time, a final snapshot including current tolerances and audit events. Rejection requires a rationale. Decided decisions are immutable (`409 prince2_decision_locked`).

## APIs and UI

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/projects/{id}/prince2` | Governance workspace: tailoring, principles, roles, tolerances/escalations, products, registers, decisions, processes, config, options, summary and permissions. |
| PATCH | `/api/projects/{id}/prince2` | Update tailoring (`size`, `environment`, `notes`, `principles`), role user mappings and tolerance thresholds/baselines. |
| POST | `/api/projects/{id}/prince2/products` | Create management product. |
| PATCH | `/api/projects/{id}/prince2/products/{productId}` | Update product, increment version and approval metadata. |
| DELETE | `/api/projects/{id}/prince2/products/{productId}` | Delete unlinked product. |
| POST | `/api/projects/{id}/prince2/registers` | Create register entry. |
| PATCH | `/api/projects/{id}/prince2/registers/{registerId}` | Update register entry. |
| DELETE | `/api/projects/{id}/prince2/registers/{registerId}` | Delete register entry. |
| POST | `/api/projects/{id}/prince2/decisions` | Propose stage gate, board decision or exception with tolerance snapshot. |
| POST | `/api/projects/{id}/prince2/decisions/{decisionId}/decide` | Approve/reject/defer pending decision with immutable snapshot and audit. |

The framework-projected navigation/tree shows **PRINCE2 governance** when the overlay is enabled; project overview also links to `#/projects/:id/prince2`. The workspace rich screen mounts inside the framework `project-prince2` slot and renders tailoring/principles, process ceremony links, role/responsibility cards, tolerance cards with escalation alerts, bootstrap-table product and register lists (row click edits for editors, explicit icons retained), decision cards with board approve/reject/defer modals and a recent governance audit history. Modals drive product, register, decision and tailoring/role/tolerance changes using metadata from `config/itsm/projects.json`.

## Lifecycle, transfer and demo fixture

- `prince2_governance.json` is included in tenant blueprints/full exports (`prince2Governance` section), imported/cloned with project, role/user, work item, sprint, incident, change and release reference remapping and fresh record ids, and purged by tenant cascade deletion.
- The standing verification project (`VER`) uses `governanceFramework: prince2` with Scrum delivery and seeds tailored size/environment, all seven role mappings, baselines/tolerances, baselined PID, business case and draft highlight report, risk/quality/issue/benefit register entries, an approved stage-gate decision and a pending exception decision triggered by a benefit tolerance escalation.
- Tests: PHP `tests/run.php` covers framework validation, default metadata, tailoring/roles/tolerances, role-slot eligibility/incompatibilities, contextual role/stage/tolerance attributes, tolerance warning/exceeded states, product/register CRUD/versioning/locks/validation, decision permissions/separation of duties/immutable snapshots, AppModel HTTP runtime and effective-access parity, ceremony definitions and records alongside Scrum, project/tenant scoping, export/clone remapping, demo fixture and deletion. DOM `tests/dom/projects.test.mjs` and `tests/dom/project-port.test.mjs` cover framework slot mounting, projected navigation/methods, tailoring/principles, roles, tolerance escalation, process ceremony links, bootstrap-table product/register lists and product/register/board-decision modal submissions.
