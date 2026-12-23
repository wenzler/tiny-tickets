# Reporting read models and KPI reports

## Endpoints

- `GET /api/reports/definitions` - report/KPI definitions, bounded JSON-mode limits and `metricFormats` (`unit`, `precision`, `label` per metric) from `config/itsm/reports.json`.
- `GET /api/reports/kpis` - manager KPI report (`app:tiny_tickets:reports.view`). Supports `from`, `to`, `timezone` (IANA name; defaults to tenant timezone), `serviceId`, `groupId`, `customerOrganisationId`, `contractId`, `priority`, `category`, `limit` and `format=csv`.
- `GET /api/reports/kpis/export` - CSV attachment export with safe formula-injection escaping and `Content-Disposition` filename.
- `GET /api/reports/service-owner` - existing service-owner report, preserved for backward compatibility.

## Query contract

- Dates are inclusive local calendar days in the selected timezone, converted to UTC ISO boundaries. When omitted, the range defaults to the last 30 days ending today in the selected timezone (tenant timezone by default). Invalid dates, reversed ranges, ranges over the configured maximum (`maxRangeDays`), invalid timezones and invalid limits return `422 validation_failed`.
- Row limits default to 2000 and cap at 5000 (`config/itsm/reports.json` `reports.jsonModeLimits`). `scope.bounded`, `scope.rowLimit`, `scope.truncated` and per-dataset counts are returned with every KPI report.
- KPI values are raw numbers (or `null`) and `metricFormats` is returned in `GET /api/reports/kpis`; the browser formats units/precision with `Intl` and CSV export derives its unit column from the same metadata.
- SQLite and PostgreSQL storage push date, filter, service-membership and limit predicates into indexed tenant table queries (`SqlDocumentStore::reportingRows` / `PostgresDocumentStore::reportingRows`; PostgreSQL date windows also prune time partitions). JSON storage applies the same filter semantics in PHP and returns identical aggregates for the same fixture data, with documented bounded row limits.
- Filters apply to the entity types that support them (e.g. priority for incidents/problems/service requests; support group for incidents/problems/service requests; service membership via linked CI ids for incidents/changes/problems/service requests/knowledge).

## KPI sections

Incidents (volume, open/resolved, MTTA minutes, MTTR hours, first-response and resolution SLA %, SLA attainment/breach %, near-breach, paused open/hours, reopen rate, aged backlog, open breaches, CSAT), service requests (volume, open/fulfilled, average fulfilment hours, SLA breach/near-breach, paused hours, fulfilment SLA %), changes (volume, completed/failed/cancelled, success/failure/rollback %, implementation SLA breach/near-breach and %, paused hours, emergency %, lead hours, on-time %), releases/deployment (volume, planned/ready/deploying/deployed/rolled-back/failed/cancelled, success/failure/rollback %, on-time %, average lead hours, linked changes and incidents), problems (open/closed, known errors, backlog >30 days, average resolution days, linked incidents), knowledge (lifecycle counts, stale reviews >180 days), continual improvement (PIRs, actions by status, overdue actions) and customers/contracts (organisations, active contracts, contracts expiring within 90 days).

## Offline read-model snapshots

`bin/reporting-read-model --tenant=<slug|id> [--from=YYYY-MM-DD --to=YYYY-MM-DD --timezone=UTC] [--rebuild|--verify]` writes or checks a checksummed per-tenant KPI snapshot in `reporting_read_model.json` (stored per tenant in JSON or `tenant_documents` in SQLite/PostgreSQL). Snapshots are derived data, purged with tenant deletion, and intended for offline verification / future scheduled aggregation. The same snapshot document is stored in `tenant_documents` on PostgreSQL.

## Scope limits and future work

- Dedicated customer/contract dashboard views remain future work; KPI filters already support `customerOrganisationId` and `contractId`, and the service-owner report covers owned services.
- Portfolio/product-area reports remain postponed until a portfolio/product-area data model exists.
- Scheduled report delivery via durable jobs and additional chart libraries remain separate backlog items; offline read-model rebuild/verify snapshots are implemented.
