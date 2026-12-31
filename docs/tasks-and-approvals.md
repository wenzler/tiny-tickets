# Shared tasks, checklists and approval chains

Tiny Tickets provides a reusable, tenant-scoped workflow primitive that can be attached to supported parent records instead of building one-off task lists and approval transitions in every module. It is intentionally declarative (single/all/any/ordered chains) rather than a BPMN/workflow designer.

## Entities and storage

- `TaskDTO` (`src/Dto/TaskDTO.php`) / tenant `tasks.json` (or SQLite `tasks` table): `parentType`, `parentId`, `title`, `description`, `order`, `status` (`todo`, `in_progress`, `blocked`, `done`, `cancelled`), `assigneeId`, `groupId`, `dueAt`, `completedAt`, `completedById`, checklist items (`{id,label,done}`), creator, timestamps and a task audit-event log (`task_created`, `task_updated`, `task_status_changed`, `task_checklist_updated`).
- `ApprovalDTO` (`src/Dto/ApprovalDTO.php`) / tenant `approvals.json` (or SQLite `approvals` table): `parentType`, `parentId`, `title`, `chainName`, `mode` (`single`, `all`, `any`, `ordered`), `status` (`pending`, `approved`, `rejected`, `cancelled`, `expired`), requested-by/time, optional `dueAt`, legacy `preventSelfApproval`/`allowSelfApproval` metadata (always blocked/ignored for opt-out; decisions follow the shared approval policy), ordered `steps` (`approverType` `user|role|group`, `approverId`, step status `pending|approved|rejected|skipped|expired`, decision actor/time/note, delegation source, `selfApproved` on sole-approver self-approval) and an immutable events log.
- Repositories: `TaskRepositoryInterface` / `ApprovalRepositoryInterface` with JSON implementations (`JsonTaskRepository`, `JsonApprovalRepository`) using the same storage backend abstraction as the rest of Tiny Tickets (so SQLite stores them in dedicated `tasks`/`approvals` tables automatically).
- Task assignments/reassignments/due-date changes and approval request/decision/delegation/expiry/cancellation updates also feed the personal in-app notification inbox (`user_notifications.json`, `/api/me/notifications`); see [`user-notifications.md`](user-notifications.md). These notifications use the same role/group/user recipient resolution and never replace approval/task permission checks.

## Parent records and access

Supported parents (`WorkflowParentService::TYPES`): `ticket`, `change`, `problem`, `service_request`, `pir`. Every list/create/update/decision call resolves the parent through its owning module service (`TicketService::show`, `ChangeService::show`, `ProblemService::show`, `ServiceRequestService::show`, `PirService::showApi`), so existing ticket/change/problem/service-request/PIR permissions, CI-owner basic projections and tenant isolation govern access. Cross-tenant, missing or unauthorised parents are rejected with `403 forbidden`; unsupported parent types return `422 validation_failed`.

## Permissions

Permissions are declared in `config/itsm/permissions.json`:

- `tasks.view`, `tasks.manage`
- `approvals.view`, `approvals.request`, `approvals.decide`, `approvals.manage`

Granted to tenant administrators and the relevant coordinators/managers plus `app:tiny_tickets:support_agent` for queue work (incident, change, problem, service request, configuration managers; read-only for `problem_user`). Requesters (`service_requester`) have no task/approval permissions. Task assignees may update their own task status/checklist without `tasks.manage`.

## APIs

| Method | Path | Description |
| --- | --- | --- |
| GET | `/api/tasks?parentType=&parentId=` | List tasks for a visible parent with parent summary and task permissions |
| POST | `/api/tasks` | Create a task/checklist for a parent |
| GET | `/api/tasks/{id}` | Task detail with audit events |
| PATCH | `/api/tasks/{id}` | Update status, checklist, assignee, group, due date, title/description/order |
| POST | `/api/tasks/{id}/complete` | Mark a task done (assignee or `tasks.manage`) |
| DELETE | `/api/tasks/{id}` | Delete a task (`tasks.manage`) |
| GET | `/api/approvals?parentType=&parentId=` | List approval chains for a visible parent |
| POST | `/api/approvals` | Create an approval chain with ordered steps |
| GET | `/api/approvals/{id}` | Approval detail with step and event history |
| POST | `/api/approvals/{id}/decide` | `approve`, `reject` (reason required) or `delegate` |
| POST | `/api/approvals/{id}/cancel` | Cancel a pending request (requester/parent creator or `approvals.manage`) |

## Approval rules

- **single**: one step; approval when that step approves.
- **all**: every step must approve; any rejection immediately rejects and skips remaining pending steps.
- **any**: any one approval completes the chain (remaining pending steps are skipped).
- **ordered**: only the lowest-order pending step is actionable; approving advances to the next pending step, rejecting rejects the chain.
- **Self-approval**: governed by the shared `ApprovalPolicyService` for approvals (`reject`/`cancel` stay available to the requester). Self-approval is blocked when another active human user matches the same step principal (role member, group member, or the same explicit user); when the actor is the sole eligible approver it is allowed and recorded with `selfApproved: true` on the step and approval events. The requester cannot opt out via `allowSelfApproval`; setting it is ignored and stored as `false`. If the tenant has **Strict four-eyes approvals** enabled (Administration -> Workspace settings, `strictFourEyes` on the tenant), self-approval is always blocked. Service/API-only accounts, inactive users and global master administrators are not counted as peers.
- **Delegation**: an eligible approver can delegate their pending step to another active tenant user; the delegation is audited and the new approver must still satisfy self-approval rules.
- **Expiry**: a pending request past `dueAt` is marked `expired` with pending steps expired; later decisions return `409 approval_expired`.
- Rejections require a reason (`3-1000` chars). Decisions and step changes are appended to the approval's event log; invalid state transitions return `409` conflict codes (`approval_not_pending`, `approval_expired`).

## UI integration

`public/assets/js/ui/workflow-panel.js` renders a shared **Tasks & approvals** card on incident, change, problem, service-request and PIR views:

- tasks list with status badges, assignee/group/due date, checklist checkboxes, complete/delete actions and an **Add task** modal using the data-driven `task` form template;
- approval cards with chain mode/status, four-eyes policy label, ordered steps, step decisions (including a `self-approved - sole approver` marker) and Approve / Reject / Delegate / Cancel-action modals;
- a **Request approval** modal for chain name, mode, due date and one or more step rows (user/role/group principal selectors populated from metadata); the requester cannot opt out of self-approval policy.
- A read-only workflow panel is unavailable to users without workflow view permissions or parent access.

Forms: `config/forms/task.json` and `config/forms/approval_request.json` (auto-discovered by `FormRegistry`); metadata options (`taskStatuses`, `approvalModes`, `workflowParentTypes`, `taskPermissions`, `approvalPermissions`) are contributed by `TinyTicketsAppProvider` (`AppMetaContributorInterface`, #148).

## Lifecycle, transfer and demo

- Offline migration: `php bin/migrate-tenant-approval-policy [--data-dir=DIR] [--dry-run]` adds `strictFourEyes: false` to existing tenant rows and normalises legacy `approvals.json` `preventSelfApproval`/`allowSelfApproval` flags to the current policy (`true`/`false`). `php bin/migrate-remove-api-label-fields [--data-dir=DIR] [--dry-run]` removes legacy `approverLabel`/`statusLabel` fields from stored approval steps; the API resolves approver names from raw `approverType`/`approverId` references and metadata instead. Both scripts are idempotent and must be run offline for existing data.
- Tenant export/clone/import includes `tasks` and `approvals` sections and remaps parent IDs, user/group principals, tasks/approval IDs, step IDs and events; cross-tenant skipped users/groups cause affected steps to be skipped safely. Tenant deletion/cascade purge removes tasks/approvals.
- Demo seeding adds standing verification fixtures: tasks across all statuses/checklists on change/problem/service-request/PIR records and pending/approved approval chains using single/any/all/ordered modes, approved by a non-requester eligible approver (see `docs/demo.md`).

## Tests

`tests/run.php` covers task validation/checklist/completion audit, assignment permissions, approval modes/ordered gating/rejection/cancellation/self-approval policy (sole-approver audit, principal peers, strict toggle, requester opt-out ignored)/delegation/expiry, non-incident parent attachments (change, PIR) and metadata. `tests/dom/workflow.test.mjs` covers panel rendering, checklist completion, task creation modal and approval decision/request modals without a self-approval opt-out.
