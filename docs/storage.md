# Storage, data layout and backend capabilities

Tiny Tickets is designed with a clean repository boundary (`src/Contracts/*`) so the persistence backend can evolve without changing services, controllers or the API. This document describes the current JSON layout, its migration tooling and the agreed path for SQL/PDO and larger deployments.

## Current backend: JSON generation 2 (small/demo/test)

The default configuration (`TINY_TICKETS_STORAGE` not set) uses the dependency-free JSON file store. Current **generation 2** physically isolates tenants in a data tree:

```text
data/
  tenants.json                      # global tenant directory
  secrets.json                      # global users + app secret (0600)
  rate_limits.json                  # global sign-in throttle buckets
  .htaccess                         # deny-all defence in depth
  attachments/                      # blob files by attachment id (global store, tenant-checked via metadata)
  tenants/
    <tenantId>/
      groups.json
      tickets.json
      assets.json
      changes.json
      problems.json
      service_requests.json
      knowledge.json
      attachments.json
      routing_rules.json
      outbox.json
      mail_queues.json
      mail_agents.json
      tenant_directories.json
      tenant_categories.json
      tenant_value_lists.json
      sla_levels.json
      sla_calendars.json
      sla_policies.json
      sla_alerts.json
      app_grants.json
      app_grant_audit.json
      app_credentials.json
      change_templates.json
      change_calendar_windows.json
      releases.json
      feedback.json
      pirs.json
      improvement_actions.json
      customer_organisations.json
      customer_contacts.json
      customer_sites.json
      customer_contracts.json
      vulnerabilities.json
      views.json
      view_preferences.json
      governance_lifecycle_policies.json
      governance_lifecycle_ledger.json
      governance_lifecycle_stage2.json
      governance_lifecycle_reviews.json
      governance_lifecycle_approvals.json
      governance_archive_holds.json
      governance_assessments.json
      governance_assessment_templates.json
      governance_obligations.json
      governance_schedules.json
      governance_findings.json
      governance_settings.json
      governance_audit.json
      counters.json
      archive/
        <year>/
          tickets.json
          changes.json
          problems.json
          service_requests.json
          drawer_drawers.json
```

- **Tenant is the hard isolation boundary**: each tenant has its own directory and documents; tenant-scoped repositories read/write only `tenants/<tenantId>/...`. Tenant deletion removes the whole tenant directory, tenants' users in `secrets.json` and their attachment blobs.
- **Time-partitioned archives**: closed/terminal records move under the owning tenant's `archive/<year>/` tree, which is read-only for normal searches and resolvable by id; Governance lifecycle policies/ledger, stage-2 index/tombstones, review queue, four-eyes approvals and holds live in tenant documents (`governance_lifecycle_policies.json`, `governance_lifecycle_ledger.json`, `governance_lifecycle_stage2.json`, `governance_lifecycle_reviews.json`, `governance_lifecycle_approvals.json`, `governance_archive_holds.json`, `governance_assessments.json`, `governance_assessment_templates.json`, `governance_obligations.json`, `governance_schedules.json`, `governance_findings.json`, `governance_settings.json`, `governance_audit.json`). Tenant obligation overrides/custom entries, template versions and optional-framework settings export/import with blueprints/clones; operational assessment/audit/obligation-audit data is excluded from transfer and purged with cascade deletion. Governance assessment evidence lives in the restricted Doc Drawer `GOV` drawer/manifests. Archived Doc Drawer spaces are sealed as checksummed packages in `archive/<year>/drawer_drawers.json` (including blobs as verified base64) and removed from active drawer files until restored. Provider-registered aggregate/record packages live alongside core archive partitions under `archive/<year>/<objectType>.json` (Scope Crepe projects, Sale Sail leads/opportunities/offers, Work Plaza products, customers and contracts). Stage-2 long-term packages live outside the active tenant tree in the configured `cold_archive_dir` (`TINY_TICKETS_COLD_ARCHIVE_DIR`, default sibling `data-cold-archive`) through `ArchiveStorageProviderInterface`/`LocalColdArchiveProvider`; tenant deletion purges that provider directory and lifecycle files. Queue/support group is mutable routing metadata (a query filter), not a physical partition key.
- **Tenant id validation**: paths are validated (`^[A-Za-z0-9_-]{1,80}$`) before any filesystem access; no user-controlled paths.
- **Atomic writes**: every document has a sibling lock file; mutations take an exclusive lock, write a temp file and rename atomically. Nested tenant/archive directories are created on demand.
- **Read-only mode**: `TINY_TICKETS_READ_ONLY=1` refuses mutations and tenant directory deletion.

### Migrating generation-1 flat files (offline)

Older installations stored all tenants in flat root files such as `data/tickets.json`, `data/counters.json`, `data/archive/<year>/...` and `data/tenant_directories.json`. Generation 2 does **not** read those files at runtime (no compatibility shims). Convert them offline with the application stopped:

```sh
# 1. Stop the app and back up data/.
cp -a data /path/to/data-backup-gen1

# 2. Preview the conversion (writes nothing).
php bin/migrate-json-layout --dry-run

# 3. Migrate in place (writes data/tenants/<tenantId>/... and removes legacy tenant files).
php bin/migrate-json-layout

# Or migrate to a separate target directory (source left untouched):
php bin/migrate-json-layout --source=/path/to/old-data --target=/path/to/new-data
```

Options: `--dry-run`, `--force` (allow overwriting an existing target `tenants/` tree), `--keep-old` (in-place migration without deleting legacy files). The script validates tenant ids and document shapes, splits item files/counters/archives per tenant, copies global files (`tenants.json`, `secrets.json`, `rate_limits.json`) and attachment blobs when using a separate target, preserves file modes (e.g. `secrets.json` 0600), reports per-tenant file/record counts and a stable SHA-256 checksum, detects already-migrated directories and refuses unsafe overwrites.

## SQLite relational backend (PDO)

Set `TINY_TICKETS_STORAGE=sqlite` (or `'storage_driver' => 'sqlite'` in `config/config.php`) to use the PDO SQLite backend. The database defaults to `<data_dir>/storage.sqlite`; override it with `TINY_TICKETS_SQLITE_PATH` or `sqlite_path`. The JSON backend remains the default so small/demo/test deployments keep zero required PHP extensions beyond core; SQLite requires the `pdo_sqlite` PHP extension.

- **Relational schema with explicit core columns**: each collection is stored in a dedicated table (`tickets`, `changes`, `releases`, `sla_calendars`, `sla_policies`, `sla_alerts`, `problems`, `service_requests`, `knowledge_articles`, `assets`, `users`, `groups`, `tasks`, `approvals`, `outbox_messages`, `jobs`, `drawer_revisions`, ...) with `tenant_id` + `id` primary keys, `archived`/`status`/`updated_at` columns, explicit indexed columns for core/filter fields (e.g. `tickets.number`, `status`, `priority`, `group_id`, `assignee_id`, `requester_email`; `changes.reference/type/risk`; `tasks.parent_type/parent_id/status`) and a `payload` JSON column for the complete DTO. Global settings, app secrets metadata, tenant-only documents, sequence counters (`sequence_counters`) and yearly archive records (`archive_records`) have dedicated tables. Schema versioning lives in `schema_migrations` (`SqlSchema::VERSION`, currently 5 with release, SLA calendar/policy/alert and durable `jobs` tables).
- **Transactions and concurrency**: every mutation runs in `BEGIN IMMEDIATE` with `busy_timeout = 8000`, WAL journal mode and atomic collection replacement inside the transaction, so concurrent writers cannot observe partial documents and sequence/round-robin/outbox-lease operations are serialized atomically. Enabling read-only mode opens the SQLite file read-only with `PRAGMA query_only=ON` and refuses writes like the JSON store.
- **Blob storage**: attachment blobs and Doc Drawer content-addressed blobs remain protected files on disk (under the configured data directory), while their metadata lives in the SQLite tables; tenant deletion removes both metadata rows and blob directories.
- **Composition**: `App.php` selects `SqlDocumentStore` when configured and injects the same repository/service wiring; controllers and services contain no backend conditionals. `$app->storageCapabilities->driver` reports `sqlite` with `transactions = true`, `multiWriter = true`.
- **Service integration**: JSON repositories implement the shared `StorageInterface`; the SQLite store speaks the same storage contract while materialising dedicated relational tables. This keeps the complete application (incidents, changes, problems, service requests, knowledge, assets/DCIM, customers, projects, Doc Drawer, tasks/approvals, transfer/clone/delete, archiving) operational on the SQLite backend.

### Offline JSON -> SQLite migration

Stop the app, back up the JSON `data/` tree, then use the offline tool. It reads the current generation-2 tree (`tenants.json`, `secrets.json`, `rate_limits.json` and `tenants/<tenantId>/**.json` including archives), refuses legacy generation-1 flat files (run `bin/migrate-json-layout` first) and does not dual-read at runtime:

```sh
# 1. Read-only dry-run: counts, per-document records and canonical SHA-256 checksum
php bin/migrate-storage --source=/srv/tiny-tickets-data --target=/srv/tiny-tickets-data/storage.sqlite

# 2. Apply: writes a temporary SQLite database, verifies read-back counts/checksum and PRAGMA integrity_check,
#    then atomically moves the verified DB to the target. Existing target is refused.
php bin/migrate-storage --source=/srv/tiny-tickets-data --target=/srv/tiny-tickets-data/storage.sqlite --apply

# 3. Cut over
export TINY_TICKETS_STORAGE=sqlite
export TINY_TICKETS_SQLITE_PATH=/srv/tiny-tickets-data/storage.sqlite
```

Use `--replace` only for an explicit deliberate rebuild of an existing target database (the temporary DB is verified before atomically replacing the target). `--target` defaults to `<source>/storage.sqlite`; `--source` defaults to `TINY_TICKETS_DATA_DIR`.

**Backup/restore and rollback:** back up the SQLite file with `sqlite3 <db> ".backup '<backup-file>'"` or copy the database while the app is stopped (WAL/SHM sidecars must be moved with it if using a raw copy). To roll back, stop the app, restore the pre-migration JSON data directory from backup and switch `TINY_TICKETS_STORAGE=json`; the JSON tree is left intact by migration (the migration tool only reads it and creates `storage.sqlite`).

**Limitations:** SQLite is the single-node relational upgrade path; PostgreSQL/partitioning (#18), scoped full-text search (#19) and scheduled report delivery remain on the backlog. PostgreSQL job-table DDL and `PostgresJobRepository` are ready for the #18 adapter (`config/sql/postgres_jobs.sql`, `docs/jobs.md`), but live PostgreSQL storage wiring is not yet enabled. Durable background jobs/outbox are implemented with a leased CLI worker (`docs/jobs.md`), and bounded reporting read models, KPI aggregates, CSV exports and offline snapshots are implemented (see [`reporting.md`](reporting.md)). Blob files remain outside the database (as in the JSON backend), and migrations are offline (no runtime dual-reader/shim).

## Upgrading from the pre-i18n `9bb5b57`-era baseline

Stop Tiny Tickets and back up the complete data directory before any offline migration. The app reads only the current formats, so run these steps before starting the upgraded version:

1. **Flat generation-1 layout to generation-2 JSON:** run `php bin/migrate-json-layout --dry-run`, then `php bin/migrate-json-layout` (or pass `--source=DIR --target=DIR`). Skip this when the installation already uses `data/tenants/<tenantId>/`.
2. **Tenant/data generation migrations** (all idempotent; dry-run first, then apply without flags as needed for the data present):
   - `php bin/migrate-tenant-approval-policy [--data-dir=DIR] [--dry-run]`
   - `php bin/migrate-remove-api-label-fields [--data-dir=DIR] [--dry-run]`
   - `php bin/migrate-ci-option-lists [--data-dir=DIR] [--dry-run]` - scans asset records and creates tenant-managed `asset_locations`/`asset_operating_systems` entries for legacy values still referenced after the base lists were reduced to `HQ Office` / `Remote / home` and `Linux (other)`.
   - `php bin/migrate-sale-sail-approvals [--data-dir=DIR] [--dry-run]` when legacy Sale Sail offers/mail data exists.
   - `php bin/migrate-governance-lifecycle [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` - rewrites Governance policy documents for all provider object types with stage-1/stage-2 retention, next-action (including review/anonymize) and expiry-mode (including anonymize) settings plus revision, and normalises stage-2/tombstone/hold documents.
   - `php bin/migrate-governance-compliance [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` - adds obligation evidence acknowledgement fields (`evidenceStatus`, `evidenceNotes`, `lastAcknowledged*`) and assessment/finding shared-approval linkage fields (`approvalId`, `approvalStatus`).
   - `php bin/migrate-access-grants [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` - normalizes tenant core access grant documents to the canonical v1 `{version, items}` shape (idempotent).
   - `php bin/migrate-drawer-grants [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` - normalizes Doc Drawer drawer and node ACL entries to deduplicated valid `principalType`/`principalId`/`role` rows (idempotent).
   - `php bin/migrate-project-grants [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` - normalizes Scope Crepe `project_access.json` documents to the canonical v1 envelope with deduplicated valid project role entries (idempotent).
3. **SQLite cutover (if used):** run `php bin/migrate-storage --source=DIR --target=FILE` (dry-run) then add `--apply`; all JSON data migrations above must run before cutover so the SQLite database receives the migrated records. For an existing SQLite database, run `php bin/migrate-ci-option-lists --sqlite=FILE --dry-run` then without `--dry-run` while stopped (the other tools above target the generation-2 JSON tree).
4. **Restart** the web server/workers and verify the installation.

The CI list migration preserves exact stored asset values/labels, skips values already in the current base list or existing tenant entries, keeps inactive entries untouched, and is safe to re-run.

## Troubleshooting empty lists

- **Upgrading an existing generation-1 installation:** tenant records live at the old flat root files until `php bin/migrate-json-layout` runs. The app intentionally has no runtime compatibility reader. Stop the app, back up `data/`, run the migration (or `php bin/seed-demo --reset` for throwaway demo data), then restart.
- **Reads do not need write locks:** `JsonFileStore::read()` reads the atomically replaced document directly, so readable files work even on read-only directories and no `.lock` file is created for missing documents. A read failure now raises an error instead of silently returning an empty collection.
- **Check `/api/health` -> `data.storage.legacyLayoutDetected`:** true means flat generation-1 files are still present at the data root and need offline migration.
- **Seed target and web server must share the same data directory:** `TINY_TICKETS_DATA_DIR` is resolved against the installation root when relative. `bin/seed-demo` prints the exact `Data dir` it filled; make sure the web server/PHP-FPM uses the same path. `TINY_TICKETS_READ_ONLY=1` makes `bin/seed-demo` refuse before wiping anything.
- **Empty leftover tenant folders:** `bin/seed-demo --reset` removes old tenant subdirectories completely, and `bin/migrate-json-layout` no longer reports an empty `tenants/` folder as already migrated.

## Storage capabilities

`StorageCapabilitiesDTO` (`GET /api/health` -> `data.storage`, also returned in `/api/auth/context` `storage`) advertises backend limits explicitly:

| Field | JSON backend | SQLite backend | Meaning |
| --- | --- | --- | --- |
| `driver` | `json` | `sqlite` | Active storage driver (`json`, `sqlite`; PostgreSQL future). |
| `tenantScopedTree` | `true` | `false` | Data is physically partitioned per tenant directory in JSON; SQLite isolates by `tenant_id` keys/indexes. |
| `archivePartitions` | `true` | `true` | Yearly archive documents (JSON) / archive records keyed by tenant/year/type (SQLite). |
| `transactions` | `false` | `true` | No multi-document transactions in JSON; SQLite uses immediate transactions. |
| `multiWriter` | `false` | `true` | JSON uses single-node file locks; SQLite WAL/busy-timeout supports concurrent writers. |
| `fullTextHistorySearch` | `false` | `false` | Basic case-insensitive contains search over candidates; no FTS index across history yet. |
| `materializedReadModels` | `false` | `false` | Reports compute live from tenant data. |

Capabilities describe scale/feature limits, not domain permissions. Services/pages should not branch on backend internals; scale-only features should return a clear error if a backend lacks the capability.

## Repository contract tests

`tests/storage_contract.php` defines backend-neutral repository scenarios (ticket filtering/pagination and tenant isolation, group round-robin cursors, tenant sequences, outbox lease exclusivity, view/improvement-action/attachment CRUD and isolation, persistence across fresh repository instances, capabilities shape). `tests/run.php` runs the JSON contract suite and a SQLite backend/migration/read-only/relational-table test (the SQLite section executes when the `pdo_sqlite` extension is loaded and reports a skip-compatible pass otherwise). PostgreSQL remains a future adapter.

## Roadmap: SQL/PDO and larger installations

Tiny Tickets' domain is relational (tickets, changes, problems, service requests, knowledge, assets, users, groups, contracts, feedback, views, events and links) and SQL/PDO is the agreed primary scale path. JSON remains a deliberately limited small/demo/test backend.

Design constraints (tracked as sub-issues of #14 / #15-#21):

- **Contracts, not SQL emulation**: typed query DTOs and purpose-built repository/read-model methods; do not build a SQL parser/mini-query engine in JSON or a generic ORM.
- **SQLite/PDO** as dependency-free single-node upgrade; **PostgreSQL** for larger/multi-user deployments. Tenant boundary and time partitions (year/month) for high-volume tables; support group/queue is indexed metadata, not a shard key.
- **Search**: exact id/reference lookup always indexed; structured filters use indexes/partition pruning. Term search is scoped to tenant + caller permission scope + active/recent window by default; archived/all-history search is explicit/bounded; FTS5/tsvector/trigram in SQL, optional external search adapter only if needed. No unbounded leading-wildcard scans over all history.
- **Jobs/outbox**: durable job table/JSON queue plus external leased CLI worker (`bin/job-worker`, `docs/jobs.md`); no daemons or remote feed fetching inside HTTP paths. External NIST/NVD feed sync belongs to the external worker posting to `/api/vulnerabilities/import`.
- **Offline migrations**: schema/data format changes ship a `bin/` migration script to rewrite data to the current generation; app code reads only the current format. Governance lifecycle policies for all provider object types and stage-2/hold documents are normalised with `php bin/migrate-governance-lifecycle [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` (idempotent; JSON and SQLite). Governance obligation evidence and assessment/finding approval-link fields are backfilled with `php bin/migrate-governance-compliance [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` (idempotent; JSON and SQLite). The raw API presentation pass removes stored approval display labels and composite CI snapshot labels with `php bin/migrate-remove-api-label-fields [--data-dir=DIR] [--dry-run]` (idempotent; covers active and archived service requests). The reduced CI option-list pass materializes legacy referenced location/OS values as tenant entries with `php bin/migrate-ci-option-lists [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` (idempotent; JSON and SQLite).
- **Reporting**: bounded queries/read models/aggregates rather than loading whole tenant collections in SQL mode.
