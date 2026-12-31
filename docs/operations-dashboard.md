# Service operations dashboard

The **Operations** dashboard (`#/operations`) is the cross-service reliability view for service operations managers, team leads and service managers. It composes existing data with no new persisted format and respects existing asset/ticket visibility.

## API

`GET /api/operations/dashboard` returns:

- `scope`: count of visible services and ticket scope note (`tickets linked to visible services`).
- `metrics`:
  - services, services with risks, services with KCS gap, services below 90% resolution SLO
  - open incidents, open major incidents, open SLA-breached incidents, unassigned open incidents, on-hold incidents
  - active changes, open problems, open service requests
  - risk counts by severity
  - current-year response/resolution SLO compliance (`sloCurrentYear`)
- `satisfaction`: CSAT aggregate for feedback on incidents linked to visible services.
- `vulnerabilities`: summary/findings union across visible services + dependency closures.
- `risks`: top service risks (derived by `ServiceProfileService`: CMDB refresh/EOL/vendor/compliance issues, critical/high vulnerabilities, KCS gaps, open major incidents, open SLA breaches), linked to service profiles.
- `serviceHealth`: per-visible-service row with owner/support group, open counts, major/breached counts, resolution/response compliance, CSAT, vulnerability count, KCS gap flag and risk counts.
- `workload`: open visible-service incidents grouped by support group (open/unassigned/major/on-hold) and top assignees.
- `priorityIncidents`: open visible-service incidents ranked by major -> breached -> unassigned -> critical/high priority, with queue/assignee, resolution due and service links.
- `activeChanges`: upcoming/current active changes linked to visible services.

Major incident command/comms workflow (#10) is available on incident detail and the main dashboard; the least-privilege monitoring ingestion role and recipe (#8, [`monitoring-ingestion.md`](monitoring-ingestion.md)) are implemented. Further SQL materialized read models remain tracked gaps.

## UI

`public/assets/js/ui/tiny-tickets/operations.js` (framework-projected AppModel screen `/reports/operations`) renders KPI cards, top risks, reliability summary, support workload bars, priority incidents table, service health table and active change pipeline. Links open ticket/change/service profile records. The operations dashboard route is reachable from the Reports workspace for roles with operational/asset/report visibility permissions.

## Implementation

- `ServiceProfileService::operationsDashboard(AuthContextDTO $ctx)` uses the shared `snapshot`/`analyzeService`/`risksForAnalysis`/`slaYearStats` helpers.
- `ServiceProfileController::operations()` + route in `SlaModule`; `dataSource.getOperationsDashboard()`; `slm.js` route/nav.
- Tests: PHP aggregation/isolation test and jsdom rendering test.
