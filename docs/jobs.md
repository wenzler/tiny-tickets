# Durable background jobs and CLI worker

Tiny Tickets provides a storage-backed durable job/outbox abstraction for work that should not block HTTP requests: SLA alert sweeps, archival, future retention/scheduled exports and external-agent style tasks. HTTP mutations only validate/enqueue rows; no worker daemon is required for request paths to succeed.

## Storage and data model

Jobs use `JobDTO` fields: `id` (`job_...`), optional `tenantId` (null for global jobs), `type`, `payload` (JSON object), `status` (`queued` / `leased` / `succeeded` / `dead_letter`), `attempts`, `maxAttempts` (default 5), `availableAt`, `leasedBy`, `leasedUntil`, `lastError`, `idempotencyKey`, `result`, `createdAt`, `updatedAt`, `finishedAt`.

- **Tenant-runtime placement:** jobs with a `tenantId` live inside that tenant's own volume (`tenants/<tenantId>/jobs.json` for JSON, the tenant SQLite/PostgreSQL volume for SQL backends). Only platform/global jobs (`tenantId: null`) live in the control-plane `jobs.json`. Claiming walks tenant volumes first, then platform jobs; `--tenant=<slug|id>` scopes a worker to one tenant runtime. Payloads/results are size-capped at 64 KiB after secret redaction.
- **SQLite/PDO tenant volume:** each tenant SQLite database has the indexed `jobs` table (schema migration 5) with `id` primary key, nullable `tenant_id`, `type`, `status`, `attempts`, `max_attempts`, `available_at`, `leased_by`, `leased_until`, `idempotency_key`, `last_error`, JSON `payload`/`result`, timestamps, and indexes for claim `(status, available_at, leased_until)`, `(tenant_id, status)`, `(type, status)` plus a partial unique index on `(COALESCE(tenant_id,''), idempotency_key)`. Claiming runs inside `BEGIN IMMEDIATE` transactions and atomically updates leased rows so concurrent worker processes/connections cannot claim the same job.
- **PostgreSQL tenant volume:** `PostgresJobRepository` implements the same repository contract over PDO for the `jobs` table defined in `config/sql/postgres_jobs.sql` (also included in `config/sql/postgres_schema.sql`; `PostgresJobRepository::migrationStatements()` exposes the same DDL). It uses transaction-scoped `SELECT ... FOR UPDATE SKIP LOCKED` row locking for concurrent lease claims, handles concurrent idempotency unique violations (`SQLSTATE 23505`) by returning the existing job, and stores redacted payload/result JSON in TEXT columns. The shared repository contract and application backend integration tests run against PostgreSQL when `TINY_TICKETS_TEST_POSTGRES_DSN` is configured (skipped clearly otherwise).
- **Idempotency:** an optional `idempotencyKey` is unique per tenant scope (or global scope for null tenant). Repeated enqueue returns the existing job with `created: false`.
- **Secret redaction:** payload keys matching password/secret/token/api_key/authorization/cookie/credential/private_key (case-insensitive, recursive) are replaced with `[redacted]` before storage. Payloads over 64 KiB are rejected. Handler error messages are sanitised (credential-like `key=value` patterns redacted, single-line, max 500 chars) and the CLI never prints credentials.

## Multi-node HA workers (#90)

In HA mode, tenant PostgreSQL volumes and the shared PostgreSQL control plane hold jobs/outbox state rather than node-local files; `PostgresJobRepository` claims via `SELECT ... FOR UPDATE SKIP LOCKED` and tenant job documents are protected by transaction advisory locks. Multiple `bin/job-worker` nodes/processes use distinct `--worker` ids and safe atomic claims, lease expiry recovery, idempotency keys and handler-level idempotence so failover/reconnect cannot double-email or duplicate events. `/api/health/ready` checks shared control/PG storage and worker node roles; set `TINY_TICKETS_NODE_DRAINING=1` to stop new traffic before stopping a node. See [`ha-operations.md`](ha-operations.md).

## Worker leases, retries and dead-letter

`JobRepositoryInterface::claim(workerId, limit, leaseSeconds, types, tenantId?)` atomically claims due `queued` jobs (`availableAt <= now`) and expired `leased` jobs (`leasedUntil <= now`), increments `attempts`, records `leasedBy`/`leasedUntil` (`now + leaseSeconds`) and returns the leased jobs. Expired leases that already reached `maxAttempts` are moved to `dead_letter` with `Lease expired after maximum attempts.`

Handler failures set `lastError`, clear the lease and either:

- requeue as `queued` with `availableAt = now + backoff`, where backoff starts at 30s and doubles per failed attempt, capped at 3600s (customizable on `JobService`), or
- move to `dead_letter` with `finishedAt` when `attempts >= maxAttempts`.

Successful handlers store a bounded JSON `result`, clear errors/leases and record `finishedAt`. Handlers must be idempotent because execution is at-least-once (crashed workers become reclaimable after lease expiry).

## Handler registry and core consumers

`JobHandlerInterface` exposes `type()` and `handle(JobDTO $job): array`; `JobHandlerRegistry` registers unique types and reports available types. `JobService` owns enqueue/list/inspect/dispatch logic, payload redaction, idempotency and backoff.

Built-in handlers:

- `sla_check` (`SlaCheckJobHandler`): wraps `SlaAlertService::checkTenant()` (tenant-scoped job; payload `dryRun`) or `checkAll()` (global job). Idempotent SLA near-breach/breach alerts and outbox escalation pointers remain owned by the existing SLA service.
- `archive_records` (`ArchiveRecordsJobHandler`): wraps core record `ArchiveService::run()` with payload `{olderThanDays?:90, dryRun?:false}`.
- `data_lifecycle` (`DataLifecycleJobHandler`): runs Governance tenant lifecycle policies (`{dryRun?, objectTypes?}`, tenant-scoped job or all tenants when global) through `DataLifecycleService::runSystem()`, covering core records and Doc Drawer packages through stage-1 near-line, stage-2 cold archive moves and retention-snapshot expiry while respecting legal holds and recording ledger entries as `Data lifecycle scheduler`.
- `governance_assessments` (`GovernanceAssessmentJobHandler`): runs due Governance assessment schedules (`{now?}`, tenant-scoped job or all tenants when global) idempotently per schedule/period, creates draft assessment cycles (never auto-approves), and queues idempotent outbox due-soon reminders / overdue-unowned escalations with generic references only.
- `skywriter_plan_advance` (`SkywriterPlanJobHandler`): resumes a durable Skywriter plan (`{planId}`) after worker restart or a step-operation timeout; advances ready dependency-ordered steps, detects timeouts, runs pending compensation/rollback, and is idempotent against plan/step/lease/epoch state. Plans schedule their own bounded follow-up jobs; no separate scheduler is added. See [`skywriter.md`](skywriter.md).
- `webhook.deliver` (`WebhookDeliveryJobHandler`): performs one signed outbound webhook POST attempt for a queued delivery record (`{deliveryId}`); retries with the shared backoff/dead-letter policy and updates the webhook delivery log. See [`webhooks.md`](webhooks.md).
- `report_deliver` (`ReportDeliveryJobHandler`): executes a scheduled KPI report delivery job (`{subscriptionId, runKey, periodKey, triggeredBy}`), renders the bounded KPI CSV with saved filters/window/timezone and queues one `scheduled_report` outbox message per recipient through the tenant mail account; run history is recorded in `report_runs.json` and failures retry through the shared job policy. See [`reporting.md`](reporting.md).

Additional core or external-agent job types can be registered in `App`/the CLI worker without changing the queue or request paths. Enqueueing an unknown type is allowed (to prepare external-worker jobs), and a worker without a handler marks attempts failed/dead-lettered with `No handler registered for job type`.

## CLI: `bin/job-worker`

Examples:

```sh
# Enqueue a real SLA dry-run job for a tenant (idempotent key)
php bin/job-worker --enqueue=sla_check --tenant=northwind --payload='{"dryRun":true}' --idempotency-key=sla-hourly

# Inspect jobs/status (works read-only; payloads/results are redacted)
php bin/job-worker --inspect --status=queued --type=sla_check --tenant=northwind --json

# Preview due jobs without claiming/executing
php bin/job-worker --dry-run --type=sla_check --json

# Process one bounded batch and exit (recommended cron mode)
* * * * * cd /srv/tiny-tickets && php bin/job-worker --once --limit=20 --lease=60 --json >> /var/log/tiny-tickets-jobs.log 2>&1

# Long-lived worker loop: stops gracefully on SIGTERM/SIGINT between batches
php bin/job-worker --limit=20 --lease=60 --type=sla_check,archive_records,data_lifecycle,webhook.deliver,report_deliver --worker=cron-a
```

Flags: `--once`, `--limit` (1-100 default 10), `--lease` seconds (min 1, default 60), `--worker` id (`[A-Za-z0-9_.:@-]{1,100}`), `--type=a,b` filter, `--tenant=<slug|id>` to scope dispatch/dry-run to one tenant runtime, `--json` machine-readable batch/summary output, `--inspect` with `--status`/`--type`/`--tenant`/`--limit`, `--dry-run`, `--enqueue=<type>` with `--tenant` (slug or id), `--payload` JSON object, `--idempotency-key`, `--max-attempts`, `--available-at`, `--help`. Read-only deployments allow `--inspect` but reject enqueue/worker mutations cleanly. Multiple cron/worker processes are safe; `--once` exits after one bounded batch.

Long-lived worker mode uses `pcntl_signal` when available for graceful SIGTERM/SIGINT shutdown; without `pcntl`, use `--once` from cron/systemd timer.

## Scheduled report scheduler: `bin/send-reports`

`bin/send-reports` is the scheduling companion to the durable worker for KPI report subscriptions. Run it from cron (for example every minute) alongside `bin/job-worker --once`:

```sh
* * * * * cd /srv/tiny-tickets && php bin/send-reports --json >> /var/log/tiny-tickets-reports.log 2>&1
* * * * * cd /srv/tiny-tickets && php bin/job-worker --once --limit=20 --type=report_deliver --json >> /var/log/tiny-tickets-jobs.log 2>&1
```

Flags: `--tenant=<slug|id>` (scope to one tenant), `--subscription=<id>` (queue a manual run for one subscription), `--dry-run` (report due schedules without enqueuing), `--json`. Enabled subscriptions whose UTC schedule slot is due are enqueued as idempotent `report_deliver` jobs once per daily/weekly/monthly period; repeated runs are skipped. Read-only deployments reject scheduler writes cleanly.

## Lifecycle and limits

- Tenant transfer bundles do **not** export runtime queue records/jobs (like outbox bodies); jobs are operator runtime state. Tenant cascade deletion purges the tenant volume (including tenant `jobs.json`/SQL jobs rows) while preserving platform jobs in the control store. Expired/old success/dead-letter rows can be removed via `JobService`/repository delete or direct maintenance tooling.
- Core HTTP actions remain bounded and successful when no worker runs; work stays queued for later cron/manual execution.
- **Tests:** `tests/storage_contract.php` covers JSON job create/idempotency/claim/reclaim/list/purge/delete; PHP tests cover secret redaction and validation, idempotency scoping, success/retry/backoff/dead-letter/unknown handler, expired lease recapture, real `sla_check`/`archive_records`/`data_lifecycle`/`governance_assessments`/`webhook.deliver`/`report_deliver` handlers, tenant deletion/export exclusion, CLI inspect/enqueue/idempotency/dry-run/once/concurrent worker exclusivity/read-only behavior, SQLite migration/indexed table/cross-connection atomic claims and PostgreSQL contract/application integration when `TINY_TICKETS_TEST_POSTGRES_DSN` is set.
