# Release and deployment management

Tiny Tickets adds lightweight ITIL release and deployment management on top of the existing change workflow: approved changes can be grouped into a planned release, scheduled in a UTC deployment window linked to a maintenance window, checked with a go/no-go checklist, started together and recorded as deployed, rolled back or failed - with linked post-release incidents, PIRs and improvement actions.

## Entity model

Releases are stored per tenant in `releases.json` and receive per-tenant `REL-000001` references from `counters.json` (`releaseCounters`).

`ReleaseDTO` fields:

- `id`, `tenantId`, `reference` (`REL-...`), `name`, `description`, `version`;
- `ownerId` (tenant user; defaults to the creator when omitted), `supportGroupId` (optional tenant support group);
- `status`: `planned`, `ready`, `deploying`, `deployed`, `rolled_back`, `cancelled`;
- `plannedStart`, `plannedEnd` (UTC timestamps), optional `maintenanceWindowId` (must reference an active maintenance window, not a freeze);
- `changeIds` (many linked changes; at least one required to become ready/deploy);
- `goNoGo`: checklist items `{id, label, done, notes}`;
- execution/outcome fields: `actualStart`, `actualEnd`, `outcome` (`deployed`, `rolled_back`, `failed`), `outcomeNotes`, `rollbackReason`, `verificationResult` (`verified`, `failed`, `not_verified`), `incidentIds` (linked post-release/incident records);
- `createdById`, `cancelledAt`, `cancelledById`, `cancelReason`, `createdAt`, `updatedAt`, `events` (audit timeline).

`ReleaseService` owns workflow and events (`release_created`, `release_updated`, `release_ready`, `release_started`, `release_outcome_recorded`, `release_cancelled`). Existing change statuses and transitions are unchanged: release deployment calls `ChangeService::start()`/`complete()` for linked changes.

## Workflow and rules

1. **Create** (`POST /api/releases`) creates a `planned` release. Validation covers name/version, UTC window order, owner/support-group membership in the tenant, existing linked changes (cancelled changes cannot be newly linked), maintenance-window type and go/no-go labels.
2. **Edit** (`PATCH /api/releases/{id}`) is allowed only while `planned` or `ready`. Deploying, deployed, rolled-back and cancelled releases are read-only (`409 release_not_editable`).
3. **Mark ready** (`POST /api/releases/{id}/ready`) requires:
   - at least one linked change (`409 release_no_changes`);
   - every linked change in `approved` status (`409 release_changes_not_approved` with `details.changes`);
   - every go/no-go item complete (`409 release_go_no_go_incomplete` with `details.remaining`).
4. **Start deployment** (`POST /api/releases/{id}/start`, from `ready`) re-validates changes approved, go/no-go complete, then checks:
   - active freeze windows overlapping the release window across linked CIs **or** any linked change window (`409 release_freeze` with `details.freezes`);
   - collisions from every linked approved change against other approved/in-progress changes on shared CIs (`409 release_collision` with `details.collisions`).
   On success linked `approved` changes are started through `ChangeService` (status `in_progress`, events), the release moves to `deploying` and `actualStart` is recorded.
5. **Record outcome** (`POST /api/releases/{id}/outcome`, from `deploying`) accepts `outcome` (`deployed` | `rolled_back` | `failed`), `outcomeNotes`, `verificationResult`, optional `rollbackReason` (required 3-2000 chars for rolled-back/failed outcomes) and `incidentIds` (tenant tickets). The authoritative rule for linked changes is explicit and automatic:
   - `deployed` -> release becomes `deployed`; any linked changes still `in_progress` are completed (`ChangeService::complete` outcome `completed`) with a release note.
   - `rolled_back` / `failed` -> release status becomes `rolled_back` with `outcome` preserving `rolled_back` vs `failed`; linked changes still `in_progress` are marked `failed` with the rollback reason.
   Changes that already reached a terminal outcome are left as recorded. The release event includes outcome, verification result, rollback reason, linked incidents and change ids.
6. **Cancel** (`POST /api/releases/{id}/cancel`) is allowed from `planned`/`ready` with a 3-500 char reason; linked changes are not modified.

## Permissions and scope

Release permissions reuse change permissions:

- view/list/detail: `app:tiny_tickets:changes.viewAll` or `app:tiny_tickets:changes.manage`;
- create/edit/ready/start/outcome/cancel: `app:tiny_tickets:changes.manage` (change coordinator, change manager, master administrator).

Scoped CI/queue assignments follow the same rules as changes: releases are matched by the union of linked changes' affected CIs and the release support group; a scoped manager can only manage releases whose linked CIs/group fall in scope. Non-change requesters receive `403 forbidden`; missing releases or releases outside visibility return `404 release_not_found`.

## APIs and constructors

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/releases` | Scoped release overview `{items, counts, summary}` with status counts, linked change count, go/no-go progress and collision/freeze warnings. Optional `status` filter. |
| POST | `/api/releases` | Create a planned release (`name`, `version`, `description`, `ownerId`, `supportGroupId`, `plannedStart`, `plannedEnd`, `maintenanceWindowId`, `changeIds`, `goNoGo`). |
| GET | `/api/releases/{id}` | Release detail: linked changes, assets, maintenance window, go/no-go items, collisions/freezes, readiness blockers, incidents, linked PIRs/improvement actions, events and permissions. |
| PATCH | `/api/releases/{id}` | Edit a planned/ready release. |
| POST | `/api/releases/{id}/ready` | Complete readiness checks and move `planned -> ready`. |
| POST | `/api/releases/{id}/start` | Re-check readiness/freeze/collision gates, start linked changes and move `ready -> deploying`. |
| POST | `/api/releases/{id}/outcome` | Record `deployed` / `rolled_back` / `failed` with notes, rollback reason, verification result and linked incidents; synchronize linked changes. |
| POST | `/api/releases/{id}/cancel` | Cancel a planned/ready release with a reason. |

`GET /api/changes/calendar` now returns `{from, to, changes, windows, releases}`. Release markers include id/reference/name/version/status/planned window, `changeCount`/`linkedChangeCount`, and `hasCollisions`/`collisionCount` plus `hasFreezeConflict`/`freezeCount`. The month view displays release markers, a release-window section and a legend without changing the existing change/freeze/maintenance feeds.

## UI

- **Releases** (`#/releases`, framework-projected screen rendered from the Tiny Tickets AppModel with `public/assets/js/ui/tiny-tickets/` components) lists scoped releases with Active/Past/All tabs and status/outcome counters, opens create/edit modals from `config/forms/release.json`, and links to detail pages. Legacy `pages/releases.js` and `modules/releases.js` descriptors were deleted in the framework port/closure.
- **Release detail** (`#/releases/{id}`, framework slot `ui/tiny-tickets/release-detail.js`) shows linked changes, UTC window, maintenance window/owner/group, inline go/no-go checkboxes, deployment-check warnings (collisions/freezes), linked incidents, PIRs and improvement actions, audit timeline and action buttons (Edit, Mark ready, Start deployment, Record outcome, Cancel). Outcome uses `config/forms/release_outcome.json`; cancellation uses `config/forms/release_reason.json`.
- **Change calendar** (`#/change-calendar`) renders release markers and a release-window section with linked change counts and warning badges.
- **KPI report** (`#/reports/kpis`) includes a Releases & deployment section alongside change metrics (success/failure/rollback rates, emergency ratio, lead time and on-time completion).

## Reporting and follow-up links

`ReportingService::kpiReport()` adds `kpis.changes.rollbackRatePercent` and a `kpis.releases` section with volume, planned/ready/deploying/deployed/rolledBack/failed/cancelled counts, success/failure/rollback percentages, on-time percentage, average lead hours, linked changes and linked incidents. `ReportingQueryService` reads `releases.json` through the same bounded/sqlite query window as other datasets, and `config/itsm/reports.json` exposes the `releases` definition.

Failed/rolled-back releases can be linked to follow-up work:

- `PirDTO` supports optional `releaseId` and `changeId` (validated in the tenant); the release detail returns `linkedPirs` matched by release, linked change or linked incident, and offers **Create draft PIR**.
- Improvement actions support source type `release_failure` (in addition to `change_failure`) with `sourceId` set to the release id; release detail returns `improvementActions` matched by `release_failure`/release id or `change_failure`/linked change id, and offers an improvement-action modal prefilled with the source.

## Transfer, clone and deletion

Releases (including outcome metadata, go/no-go checklist, linked changes/incidents and owner/group/window references) are included in both blueprint and full tenant transfer bundles. Import/clone remaps ids/references: new `REL-` reference, owner/support-group/window ids, linked `changeIds` to cloned changes (when full transaction data is present), `incidentIds` to cloned tickets, PIR `releaseId`/`changeId` and improvement-action `release_failure` `sourceId`. `counters.json` includes `releaseCounters`; `releases.json` is purged on tenant deletion and included in JSON layout migration. SQLite storage creates a dedicated `releases` table (schema migration 3).

## Demo verification fixture

The demo seeder adds three standing releases:

- **December payroll & portal service pack** - planned release grouping two approved demo changes with one incomplete go/no-go check;
- **January infrastructure readiness release** - ready release with all go/no-go checks complete and deployable linked change;
- **Emergency firewall recovery release** - rolled-back/failed release with a linked resolved incident, a draft PIR linked via `releaseId`/`changeId`, an improvement action sourced from `release_failure`, rollback reason and failed verification result.

## Tests

- PHP (`tests/run.php`): release validation and permissions; go/no-go gating; unapproved-change blocking; ready/start transitions; freeze and collision 409 codes; linked change start/completion/failure; outcome validation, verification result, linked incidents and audit events; PIR/improvement linking; KPI/release definitions; CI-scoped visibility; blueprint/full export, clone remapping and cascade deletion; demo fixtures.
- DOM (`tests/dom/releases.test.mjs`): framework slot registration/removal of legacy module descriptor and list page create modal; detail go/no-go toggle, edit, mark ready, start, outcome recording; warning blockers and linked draft PIR/improvement action creation; calendar release markers/window section warnings.
