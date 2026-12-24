# Reporting read models and KPI reports

## Endpoints

- `GET /api/reports/definitions` - report/KPI definitions, bounded JSON-mode limits and `metricFormats` (`unit`, `precision`, `label` per metric) from `config/itsm/reports.json`.
- `GET /api/reports/kpis` - manager KPI report (`app:tiny_tickets:reports.view`). Supports `from`, `to`, `timezone` (IANA name; defaults to tenant timezone), `serviceId`, `groupId`, `customerOrganisationId`, `contractId`, `priority`, `category`, `limit` and `format=csv`.
- `GET /api/reports/kpis/export` - CSV attachment export with safe formula-injection escaping and `Content-Disposition` filename. The CSV includes `kpis`, `customer_organisation` and `customer_contract` rows plus active filter values.
- `GET /api/reports/subscriptions`, `POST /api/reports/subscriptions`, `GET/PATCH/DELETE /api/reports/subscriptions/{id}` - tenant-scoped scheduled KPI CSV report subscriptions (`app:tiny_tickets:reports.view`). Supports `daily`/`weekly`/`monthly` UTC schedules, 1-20 recipients, report window days, IANA report timezone and the same service/group/customer-organisation/contract filters as the KPI report.
- `POST /api/reports/subscriptions/{id}/run` - queues a manual `report_deliver` durable job for the subscription.
- `GET /api/reports/runs` - bounded tenant report run log (`queued`/`skipped`/`failed`, recipients, CSV filename/hash, outbox message ids and safe filter snapshot).
- `GET /api/reports/service-owner` - existing service-owner report, preserved for backward compatibility.

## Query contract

- Dates are inclusive local calendar days in the selected timezone, converted to UTC ISO boundaries. When omitted, the range defaults to the last 30 days ending today in the selected timezone (tenant timezone by default). Invalid dates, reversed ranges, ranges over the configured maximum (`maxRangeDays`), invalid timezones and invalid limits return `422 validation_failed`.
- Row limits default to 2000 and cap at 5000 (`config/itsm/reports.json` `reports.jsonModeLimits`). `scope.bounded`, `scope.rowLimit`, `scope.truncated` and per-dataset counts are returned with every KPI report.
- KPI values are raw numbers (or `null`) and `metricFormats` is returned in `GET /api/reports/kpis`; the browser formats units/precision with `Intl` and CSV export derives its unit column from the same metadata.
- SQLite and PostgreSQL storage push date, filter, service-membership and limit predicates into indexed tenant table queries (`SqlDocumentStore::reportingRows` / `PostgresDocumentStore::reportingRows`; PostgreSQL date windows also prune time partitions). JSON storage applies the same filter semantics in PHP and returns identical aggregates for the same fixture data, with documented bounded row limits.
- Filters apply to the entity types that support them (e.g. priority for incidents/problems/service requests; support group for incidents/problems/service requests; service membership via linked CI ids for incidents/changes/problems/service requests/knowledge).

## KPI sections

Incidents (volume, open/resolved, MTTA minutes, MTTR hours, first-response and resolution SLA %, SLA attainment/breach %, near-breach, paused open/hours, reopen rate, aged backlog, open breaches, CSAT), service requests (volume, open/fulfilled, average fulfilment hours, SLA breach/near-breach, paused hours, fulfilment SLA %), changes (volume, completed/failed/cancelled, success/failure/rollback %, implementation SLA breach/near-breach and %, paused hours, emergency %, lead hours, on-time %), releases/deployment (volume, planned/ready/deploying/deployed/rolled-back/failed/cancelled, success/failure/rollback %, on-time %, average lead hours, linked changes and incidents), problems (open/closed, known errors, backlog >30 days, average resolution days, linked incidents), knowledge (lifecycle counts, stale reviews >180 days), continual improvement (PIRs, actions by status, overdue actions) and customers/contracts (organisations, active contracts, contracts expiring within 90 days).

`GET /api/reports/kpis` additionally returns `filterOptions` (all caller-visible customer organisations and contracts for filter controls) and `customerDetails` with per-organisation rows (contract/active/expiring counts, incidents/open/major, service requests, CSAT) and per-contract rows (status/active state, covered assets, incidents/open/major, service requests, CSAT). Selecting `customerOrganisationId` and/or `contractId` narrows both the KPI datasets and the dashboard detail rows while keeping the selector options complete. The Reports -> KPI page renders these customer/contract filters and tables next to the KPI sections.

## Scheduled report delivery

Scheduled reports are tenant configuration in `report_subscriptions.json` with bounded operational run history in `report_runs.json`. `bin/send-reports [--tenant=<slug|id>] [--subscription=<id>] [--dry-run] [--json]` scans enabled subscriptions and enqueues idempotent tenant-scoped `report_deliver` durable jobs (one per subscription and UTC schedule period; manual runs use a unique run key). The durable job worker (`bin/job-worker --once`) renders the bounded KPI CSV with the subscription's saved filters/window/timezone and queues one `scheduled_report` outbox email per recipient through the tenant mail account; core never talks SMTP and recipient privacy suppression is respected. If no outbox message can be queued the run is marked failed and the error is recorded. The KPI page provides subscription create/edit/delete/run controls, schedule and filter configuration through `config/forms/report_subscription.json`, and a run log.

Subscription configuration (without run history) transfers in blueprint/full tenant exports and clone/import with remapped service, group, customer-organisation and contract filter ids. Run history is excluded from exports and purge cascades remove both files.

## Offline read-model snapshots

`bin/reporting-read-model --tenant=<slug|id> [--from=YYYY-MM-DD --to=YYYY-MM-DD --timezone=UTC] [--rebuild|--verify]` writes or checks a checksummed per-tenant KPI snapshot in `reporting_read_model.json` (stored per tenant in JSON or `tenant_documents` in SQLite/PostgreSQL). Snapshots are derived data, purged with tenant deletion, and intended for offline verification / future scheduled aggregation. The same snapshot document is stored in `tenant_documents` on PostgreSQL.

## Scope limits and future work

- Customer/contract dashboard tables, filters and scheduled CSV delivery are implemented; the service-owner report remains the owned-service view.
- Portfolio/product-area reports remain postponed until a portfolio/product-area data model exists.
- Additional chart libraries, PDF scheduled delivery and richer report template authoring remain future work; offline read-model rebuild/verify snapshots are implemented.
