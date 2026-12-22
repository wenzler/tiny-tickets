# Change templates, standard changes and the change calendar

Tiny Tickets keeps the change workflow (draft -> submitted -> approved/rejected -> in_progress -> completed/failed, with four-eyes approval) and adds two planning layers on top of it.

## Change templates / standard change models

Tenant change coordinators and managers create reusable templates at **Changes -> Templates** (`#/change-templates`, API `/api/change-templates`). Each template stores:

- name/description and default classification (`changeType`, `risk`, `impact`, `category`);
- prefilled title, description, reason, implementation plan, rollback plan and test plan;
- optional weekly UTC schedule pattern (`scheduleDay` 0=Sunday...6=Saturday, `scheduleStartTime` `HH:mm`, `scheduleDurationMinutes`);
- the API returns these raw schedule fields only; the templates page formats the recurring window label client-side;
- `preApproved` (allowed only when `changeType` is `standard`);
- `active` flag and a monotonically increasing `version`.

Placeholders `${date}`, `${service}` and `${title}` are replaced when a template is applied. Applying a template in **New change** fills every field and, if a weekly schedule is configured, sets the next UTC window. Users can still edit any field before saving.

When a change is created with `templateId`:

- missing content is filled server-side from the template and missing dates use the template's next UTC window;
- the change stores a **snapshot**: `templateId`, `templateName`, `templateVersion` and `preApproved`; editing/deactivating the template later never changes historical changes;
- a `change_created` event records the template and version;
- a pre-approved **standard** change is created directly in `approved` status with a `change_preapproved` event and decision note `Pre-approved standard change template: <name> v<version>.` The creator is not recorded as approver (no self-approval);
- if the planned window overlaps an active change freeze, the change is still created as **draft**, with a `change_preapproval_blocked` audit event explaining the freeze. It can be moved and submitted through the normal workflow;
- a non-standard change can use a template for prefill but is never auto-approved.

Template management requires `changes.manage`. Templates are per-tenant and included in tenant export/import/clone bundles.

## Change calendar, freezes and maintenance windows

**Changes -> Calendar** (`#/change-calendar`) shows a monthly UTC calendar containing:

- changes (colour by status, links to change detail, collision/freeze warning markers);
- **releases** (rocket marker linking to `#/releases/{id}` with status, linked change count and collision/freeze warnings);
- **freeze / blackout** windows (red snow marker);
- **maintenance** windows (blue tools marker).

Calendar windows are stored in `change_calendar_windows.json` and managed by users with `changes.manage` from the calendar page or API `/api/change-calendar/windows`. Fields: `name`, `type` (`freeze`|`maintenance`), `start`, `end` (UTC), `description`, `assetIds` and `active`.

- A freeze window with **no CI ids applies globally**. A freeze with CI ids applies only when a change affects at least one of those CIs.
- Overlap is `change.plannedStart < freeze.end && freeze.start < change.plannedEnd`.
- Active freeze overlaps are included in change summaries/detail as `freezeConflicts`, `freezeCount` and `hasFreezeConflict`.
- Submitting, approving or starting an overlapping change is blocked with HTTP `409` and error code `change_freeze` (`details.freezes`). Drafts can still be saved so coordinators can plan first.
- Maintenance windows are informational planning aids; they do not block changes. The change-creation page's eight-day nearby strip shows both changes and windows and warns on freeze days.

`GET /api/changes/calendar?from=YYYY-MM-DD&to=YYYY-MM-DD` returns `{from, to, changes, windows, releases}`. The range is inclusive of UTC calendar days. Release markers include the planned deployment window, status, linked change count and collision/freeze warnings; the month view also lists release windows for the month. Calendar windows and releases are per-tenant, included in export/import/clone bundles and purged when a tenant is deleted. See [`release-management.md`](release-management.md) for release grouping, go/no-go checks and deployment outcomes.
