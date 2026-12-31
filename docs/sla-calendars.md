# Unified SLA calendars, policies, clocks, alerts and reporting

Tiny Tickets uses one SLA engine across incidents, service requests and changes while preserving the legacy 24/7 incident behaviour for tenants that have not configured a business calendar.

## Business calendars (`sla_calendars.json`)

Tenant SLA managers/admins (`app:tiny_tickets:data.manage` or `app:tiny_tickets:data.approve`) manage business calendars at **SLA & calendars** (`#/sla`, API `/api/sla-calendars`). A calendar stores:

- `name`, `timezone` (IANA timezone such as `Europe/London` or `America/New_York`), `is24x7`, `isDefault`, `active`;
- `intervals`: weekly working periods `{day: 0..6 (Sunday=0), start: HH:MM, end: HH:MM}` with non-overlapping rows per day; `24:00` is accepted as end-of-day;
- `holidays`: exception dates `{date: YYYY-MM-DD, label}` interpreted as local dates (the form accepts one `YYYY-MM-DD[, label]` per line);
- optional assignments: `supportGroupIds`, `assetIds` (CIs/services) and `contractIds`.

Validation returns clear `422 validation_failed` field errors for invalid timezones, empty/overlapping working intervals, malformed dates/labels, duplicate names and unknown tenant groups/CIs/contracts. Creating a new default calendar clears the previous default flag; inactive calendars are ignored for new clocks.

### Calendar resolution and working-time math

Precedence for an incident, service request or change is:

1. linked **contract** calendar;
2. linked **CI/service** calendar (first linked asset match);
3. linked **support group** calendar;
4. tenant **default** calendar;
5. **24/7 UTC fallback** when no calendar matches or the tenant has no calendars.

Working-minute additions are exact to the millisecond (no extra rounding beyond the whole-minute targets). Intervals are converted from the calendar's IANA timezone to UTC day by day, so clocks correctly wait for the next working interval, skip weekends/holidays and handle DST transitions (PHP's IANA timezone normalisation defines ambiguous/non-existent local times). The clock stops once the due instant is reached even mid-interval. A 24/7 calendar or legacy tenant with no calendars adds target minutes directly in UTC.

Example: a `Europe/London` Mon-Fri 09:00-17:00 calendar with a holiday on Monday 2026-03-30 started Friday 2026-03-27 16:30 UTC (16:30 GMT) for 60 working minutes finishes Tuesday 2026-03-31 08:30 UTC (09:30 BST).

## Unified incident policy precedence

Incident response/resolution targets are snapshotted at creation (and recalculated on priority/link changes) with this precedence:

1. **contract/customer entitlement** (`incidentResponseMinutes` / `incidentResolutionMinutes` on the active linked contract);
2. **service/CI SLA matrix** (`sla_levels.json` row matching the first linked CI's criticality x environment);
3. **default priority SLA** (`config/itsm/incidents.json` priority targets).

The ticket SLA projection includes `policySource` (`contract`, `service_ci_matrix`, `priority_sla`), `calendarId`, `calendarName`, `calendarTimezone`, `pauseHistory`, `nearBreach`/`responseAtRisk`/`resolutionAtRisk` alongside the existing fields. Existing incident tests and 24/7 calculations remain compatible.

## Tenant SLA policy (`sla_policies.json`)

`GET/PATCH /api/sla-policy` exposes a single tenant policy editable by data managers/admins (`data.manage` / `data.approve`):

- `incidentPauseStatuses`: additional incident statuses that pause the resolution clock; `on_hold` is always included;
- `requestResponseMinutes` and `requestFulfilmentMinutes`: service-request clocks by priority (defaults: critical 30/240, high 60/480, medium 240/1440, low 480/2880);
- `changeImplementationMinutes`: change implementation clocks by change type (defaults: emergency 240, normal 4320, standard 1440);
- `requestPauseStatuses` and `changePauseStatuses`: optional statuses whose clocks should pause;
- `nearBreachPercent`: threshold (1-100, default 20) of target remaining for near-breach/at-risk classification.

Missing policy records use these defaults so existing tenants need no migration. Pause start/resume appends pause history entries and audit events (`sla_paused`, `sla_resumed`), adds paused duration back to the resolution/fulfilment/implementation due date, and is preserved across priority/link recalculation and reopen.

## Service-request and change clocks

- `ServiceRequestDTO` stores an optional `sla` clock. Creation uses the tenant request policy maps and the effective calendar; approve/start stops the response clock; fulfillment stops the fulfilment clock; reject/cancel mark it cancelled; reopen restarts pending approval with a fresh clock state. Service request detail/list projections include the described `sla` state (`responseState`, `resolutionState`, `paused`, `pauseHistory`, calendar/policy source).
- `ChangeDTO` stores an optional implementation `sla` clock using `changeImplementationMinutes` by change type and the effective calendar. Submit/approve/start/reject/complete/cancel transition the clock (with configured pause statuses), and change detail includes `sla` described state. Existing change statuses and transitions are unchanged.

## Idempotent near-breach and breach alerts

`SlaAlertService` scans open incidents, service requests and changes and records each `(entityType, entityId, clock, threshold)` alert once in `sla_alerts.json` (`near_breach` or `breach` for `response`/`resolution` clocks). Staff escalation pointers are queued through `NotificationService` into the outbox (`sla_near_breach` / `sla_breach`) using the assignee, support-group mailbox or tenant support email in that order; no SMTP is performed by core and no alert body includes internal notes. Repeated runs skip already-recorded alerts, so outbox messages are not duplicated.

Run the checker from cron (example every 5 minutes):

```sh
*/5 * * * * cd /path/to/tiny-tickets && php bin/sla-check >> /var/log/tiny-tickets-sla.log 2>&1
# Dry run / one tenant:
php bin/sla-check --dry-run
php bin/sla-check --tenant=northwind-tech
```

`GET /api/sla-alerts` returns the recent alert log and counts for data managers or report viewers (`data.manage`, `data.approve`, `reports.view`).

## UI

- **SLA & calendars** (`#/sla`, framework-projected `TinyTicketsServiceDeskAppModel` screen `public/assets/js/ui/tiny-tickets/sla.js`) lists business calendars with intervals/timezone/holiday/assignment details, the tenant policy summary, escalation alert log and a link to the CI criticality x environment matrix in Data management.
- Data-driven forms `config/forms/sla_calendar.json` and `config/forms/sla_policy.json` handle create/edit modals; dataSource methods are `listSlaCalendars`, `createSlaCalendar`, `updateSlaCalendar`, `deleteSlaCalendar`, `getSlaPolicy`, `updateSlaPolicy`, `listSlaAlerts`.
- Ticket detail displays effective policy source, calendar/timezone, pause history alongside response/resolution clocks; service request detail modal and change detail show their SLA clocks, targets, state, near-breach/paused flags and pause history.

## Reporting

`ReportingService::kpiReport()` adds unified SLA metrics using the same engine:

- Incidents: `nearBreach`, `pausedTotalHours`, `slaAttainmentPercent`, `slaBreachPercent` (in addition to MTTA/MTTR, first-response/resolution SLA %, reopen rate, aged backlog and CSAT).
- Service requests: `slaBreached`, `slaNearBreach`, `pausedTotalHours`, `fulfilmentSlaPercent`.
- Changes: `slaBreached`, `slaNearBreach`, `pausedTotalHours`, `implementationSlaPercent`.

`ServiceProfileService` year stats also include `nearBreach` and `pausedTotalHours` and use `SlaService` for breach evaluation when available, so the service-owner report and SLA & calendars page share the same engine.

## Tenant transfer and deletion

`slaCalendars` and `slaPolicies` are included in blueprint/full tenant export, import and clone bundles. Calendar support-group, CI and contract references are remapped to the target tenant's cloned/imported records; policy maps, pause statuses, near-breach percent and default flags are preserved. Operational `slaAlerts` are not cloned. `sla_calendars.json`, `sla_policies.json` and `sla_alerts.json` are removed with tenant deletion and included in JSON layout migration. SQLite stores them in dedicated `sla_calendars`, `sla_policies` and `sla_alerts` tables (schema migration 4).

## Demo verification fixture

The demo seeder creates a default **Northwind UK business hours** calendar (`Europe/London`, Mon-Fri 08:00-18:00, Christmas Day/New Year's Day holidays, Service Desk assignment) and persists the tenant SLA policy with default maps and 20% near-breach threshold. Demo tickets, requests, changes and alerts can therefore be exercised against a real working-time calendar.

## Tests and security hardening

- PHP (`tests/run.php`): data-management change-log audit for direct SLA calendar/policy configuration writes, calendar validation/permissions/assignment precedence, DST/weekend/holiday working-time math, 24/7 compatibility, policy validation/update, incident contract->CI matrix->priority precedence and metadata, configurable pause statuses/history/events, service-request/change clocks, idempotent alerts and outbox pointer checks, KPI/profile metrics, transfer/clone remapping and cascade deletion, plus demo fixtures and platform plugin-gating/security regression coverage.
- DOM (`tests/dom/sla.test.mjs`): SLA & calendars page rendering, calendar create/edit modal payload conversion (intervals/holidays/assignments), policy edit modal nested-map conversion, and ticket/service-request/change detail SLA basis/calendar/pause-history displays.
