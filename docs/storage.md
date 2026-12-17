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
      change_templates.json
      change_calendar_windows.json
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
      counters.json
      archive/
        <year>/
          tickets.json
          changes.json
          problems.json
          service_requests.json
```

- **Tenant is the hard isolation boundary**: each tenant has its own directory and documents; tenant-scoped repositories read/write only `tenants/<tenantId>/...`. Tenant deletion removes the whole tenant directory, tenants' users in `secrets.json` and their attachment blobs.
- **Time-partitioned archives**: closed/terminal records move under the owning tenant's `archive/<year>/` tree, which is read-only for normal searches and resolvable by id. Queue/support group is mutable routing metadata (a query filter), not a physical partition key.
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

## Troubleshooting empty lists

- **Upgrading an existing generation-1 installation:** tenant records live at the old flat root files until `php bin/migrate-json-layout` runs. The app intentionally has no runtime compatibility reader. Stop the app, back up `data/`, run the migration (or `php bin/seed-demo --reset` for throwaway demo data), then restart.
- **Reads do not need write locks:** `JsonFileStore::read()` reads the atomically replaced document directly, so readable files work even on read-only directories and no `.lock` file is created for missing documents. A read failure now raises an error instead of silently returning an empty collection.
- **Check `/api/health` → `data.storage.legacyLayoutDetected`:** true means flat generation-1 files are still present at the data root and need offline migration.
- **Seed target and web server must share the same data directory:** `TINY_TICKETS_DATA_DIR` is resolved against the installation root when relative. `bin/seed-demo` prints the exact `Data dir` it filled; make sure the web server/PHP-FPM uses the same path. `TINY_TICKETS_READ_ONLY=1` makes `bin/seed-demo` refuse before wiping anything.
- **Empty leftover tenant folders:** `bin/seed-demo --reset` removes old tenant subdirectories completely, and `bin/migrate-json-layout` no longer reports an empty `tenants/` folder as already migrated.

## Storage capabilities

`StorageCapabilitiesDTO` (`GET /api/health` → `data.storage`, also returned in `/api/auth/context` `storage`) advertises backend limits explicitly:

| Field | JSON backend | Meaning |
| --- | --- | --- |
| `driver` | `json` | Active storage driver (`json`, future `sqlite`/`postgres`). |
| `tenantScopedTree` | `true` | Data is physically partitioned per tenant. |
| `archivePartitions` | `true` | Yearly archive documents exist per tenant; not indexed partitions yet. |
| `transactions` | `false` | No multi-document/multi-entity transactions. |
| `multiWriter` | `false` | Single-node file locks; whole-document rewrites. |
| `fullTextHistorySearch` | `false` | Basic case-insensitive contains search over candidate documents; no FTS index across history. |
| `materializedReadModels` | `false` | Reports compute live from tenant documents. |

Capabilities describe scale/feature limits, not domain permissions. Services/pages should not branch on backend internals; scale-only features should return a clear error if a backend lacks the capability.

## Repository contract tests

`tests/storage_contract.php` defines backend-neutral repository scenarios (ticket filtering/pagination and tenant isolation, group round-robin cursors, tenant sequences, outbox lease exclusivity, view/improvement-action/attachment CRUD and isolation, persistence across fresh repository instances, capabilities shape). `tests/run.php` runs the suite against JSON; future SQLite/PostgreSQL backends must run the same factory-level suite.

## Roadmap: SQL/PDO and larger installations

Tiny Tickets' domain is relational (tickets, changes, problems, service requests, knowledge, assets, users, groups, contracts, feedback, views, events and links) and SQL/PDO is the agreed primary scale path. JSON remains a deliberately limited small/demo/test backend.

Design constraints (tracked as sub-issues of #14 / #15–#21):

- **Contracts, not SQL emulation**: typed query DTOs and purpose-built repository/read-model methods; do not build a SQL parser/mini-query engine in JSON or a generic ORM.
- **SQLite/PDO** as dependency-free single-node upgrade; **PostgreSQL** for larger/multi-user deployments. Tenant boundary and time partitions (year/month) for high-volume tables; support group/queue is indexed metadata, not a shard key.
- **Search**: exact id/reference lookup always indexed; structured filters use indexes/partition pruning. Term search is scoped to tenant + caller permission scope + active/recent window by default; archived/all-history search is explicit/bounded; FTS5/tsvector/trigram in SQL, optional external search adapter only if needed. No unbounded leading-wildcard scans over all history.
- **Jobs/outbox**: durable SQL outbox/job table plus external leased CLI worker; no daemons or remote feed fetching inside HTTP paths. External NIST/NVD feed sync belongs to the external worker posting to `/api/vulnerabilities/import`.
- **Offline migrations**: schema/data format changes ship a `bin/` migration script to rewrite data to the current generation; app code reads only the current format.
- **Reporting**: bounded queries/read models/aggregates rather than loading whole tenant collections in SQL mode.
