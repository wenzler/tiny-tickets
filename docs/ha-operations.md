# Stateless multi-node Tiny Tickets and PostgreSQL HA operations (#90)

Tiny Tickets can run as multiple stateless web/API and worker nodes behind a load balancer against **one shared PostgreSQL primary** (with a managed hot standby for failover), shared session/rate-limit/job state, shared blob storage and the same application secret. Single-node JSON/SQLite/PostgreSQL deployments remain the default and stay fully compatible. HA mode is explicit active-active for the web tier only; it is **not** multi-master PostgreSQL or a shared database across federated installations.

## 1. Supported topology and boundaries

```text
                  HTTPS / reverse proxy / load balancer
                       /            |             \
             +---------+      +-----+-----+  +-----+-----+
             | web-1   |      | web-2     |  | web-N     |   stateless app nodes
             | HA_NODE |      | HA_NODE   |  | HA_NODE   |   (shared app.secret, no data/)
             +----+----+      +-----+-----+  +-----+-----+
                  |                 |              |
        +---------+-----------------+--------------+-----------+
        |        proxy (PgBouncer) -> one writable PostgreSQL      |
        |        primary (Patroni/repmgr/managed failover, fencing)|
        |   control database + per-tenant PostgreSQL databases      |
        |   optional read replica(s): stale-tolerant reports only   |
        +---------------------------+-----------------------------+
                                    |
                     shared blob root / object-storage gateway
                     (attachments, Doc Drawer, cold archive)
```

- **Web/API tier:** any number of stateless PHP nodes behind HTTPS/LB. Nodes own no required local state: control data, sessions, login throttles, rate-limit buckets, tenant data, jobs/outbox, audit/events and blobs live in shared stores. Local `data/` may still hold cache/temp files but is not authoritative.
- **Database tier:** one PostgreSQL primary for all writes; synchronous or asynchronous hot standby with a single managed failover/fencing mechanism (Patroni/repmgr/managed PostgreSQL or equivalent). PgBouncer/cluster endpoint provides stable connection routing, retry/backoff and stale-connection cleanup. Never create a multi-master or active-active cross-region writer topology.
- **Read replicas (optional):** only for stale-tolerant reporting/search/read paths with explicit staleness; default request/auth/provider permission checks read the primary. Do not route writes, leases, sessions, rate limits, idempotency or coordination reads to a replica.
- **Shared blob storage:** a shared filesystem volume (NFS/POSIX/CSI RWX) or an object-storage gateway mounted at the configured `shared_blob_root` (attachment/Doc Drawer/cold archive adapters use `shared_blob_root/attachments/<tenant>/<app>`, `shared_blob_root/drawer_blobs/<tenant>` and `shared_blob_root/cold_archive/<tenant>`). Node-local blob directories are rejected by HA readiness. A future direct S3 client can implement the same paths behind an external sidecar/gateway without changing core domain services.
- **Control and app secret:** `control_plane=postgres` stores tenants, `secrets.json` app settings/users, login throttles, platform jobs and control documents in the shared PostgreSQL control database behind `PlatformControlClientInterface` (`PostgresPlatformControlClient`/`PostgresDocumentStore`). Every node must use the same SQL database and same installation app secret (provided through env/secret manager; never copy mutable `data/` between nodes); rotation must be planned across all nodes as below.
- **Out of scope:** multi-master writes, active-active databases across regions, shared JSON/SQLite volumes in HA (single-host only), federated separate-database installations (see #87/#89), microservice split or enterprise KMS/WORM SIEM. Those remain separate concerns.

## 2. Configuration

`config/config.php` exposes HA settings via environment variables (defaults keep single-node JSON/SQLite/native-session behavior):

| Variable | Default | Purpose |
| --- | --- | --- |
| `TINY_TICKETS_HA_ENABLED` | `false` | Enable HA readiness/gating and shared-runtime wiring. |
| `TINY_TICKETS_NODE_ID` | host-derived | Stable node identifier shown in health/readiness/status. |
| `TINY_TICKETS_NODE_ROLE` | `web` | `web`, `worker` or `all` for operational tooling/readiness. |
| `TINY_TICKETS_NODE_DRAINING` | `false` | Draining node fails readiness (503) while liveness stays 200 so the LB removes it before shutdown. |
| `TINY_TICKETS_CONTROL_PLANE` | `local` | `postgres` required in HA; `local` keeps single-node JSON control plane and is rejected by HA readiness. |
| `TINY_TICKETS_CONTROL_POSTGRES_DSN` (or host/port/dbname/user/password/sslmode) | empty | Shared control-plane PostgreSQL connection (prefer cluster endpoint/PgBouncer DSN + secret injection, never tracked files). |
| `TINY_TICKETS_SESSION_STORE` | `native` | `shared` (`database`/`postgres` aliases) uses `SharedSessionHandler` over the shared control store; native file sessions are rejected in HA. |
| `TINY_TICKETS_BLOB_STORE` | `local` | `shared` required in HA (aliases `shared_volume`, `object`); node-local blobs rejected. |
| `TINY_TICKETS_SHARED_BLOB_ROOT` | empty | Shared volume or object-storage gateway mount root used by attachment/Doc Drawer/cold archive storage. |
| `TINY_TICKETS_HA_AUTO_MIGRATE` | `false` | Keep `false` in HA production: run `bin/postgres-migrate` once per database before starting nodes. |
| `TINY_TICKETS_READ_REPLICA_DSN` | empty | Optional reporting/replica DSN metadata; writes and coordination always use the primary. Automatic read/write split is intentionally not enabled for stale-sensitive flows. |
| `TINY_TICKETS_POSTGRES_ISOLATION` | `serializable` | Control-plane transaction isolation (`read_committed`, `repeatable_read`, `serializable`). |
| `TINY_TICKETS_POSTGRES_RETRY_ATTEMPTS` / `RETRY_BACKOFF_MS` | `4` / `100` | Bounded retry/backoff on serialization/deadlock/transient errors. |
| `TINY_TICKETS_POSTGRES_CONNECT_ATTEMPTS` / `CONNECT_BACKOFF_MS` | `3` / `200` | Bounded connection retry when starting through a proxy/failover endpoint. |
| `TINY_TICKETS_POSTGRES_STATEMENT_TIMEOUT_MS` / `LOCK_TIMEOUT_MS` / `IDLE_TX_TIMEOUT_MS` | `30000` / `10000` / `60000` | Session timeouts preventing long-held locks/transactions on clustered databases. |

Tenant storage profiles must use `driver: pgsql` (each tenant's PostgreSQL database/connection on the shared primary cluster); record-override app bindings must also use `pgsql`. `TenantStorageService::configure/test` rejects JSON/SQLite with a clear `422 validation_failed` `storage` message when HA is enabled, and `/api/health/ready` reports every offending tenant/scope. Blob-only app bindings may use the shared blob root.

## 3. Health, readiness and drain behavior

- `GET /api/health/live` (public) returns `200` with `status:"ok"`, node id/role/mode/time. It does not depend on downstream stores so the orchestrator can distinguish a dead process from a dependency outage.
- `GET /api/health/ready` (public) returns `200` when ready or `503` with detailed checks:
  - `control_plane`: `control_plane=postgres`, shared control DB reachable, schema current;
  - `session_store`: shared session handler enabled;
  - `blob_store`: shared root configured/available/writable;
  - `app_secret`: shared application secret initialized;
  - `tenant_storage`: no JSON/SQLite tenant or record-override bindings;
  - `node_not_draining`: draining nodes are not ready.
- `GET /api/health` remains the general health summary and includes `ha` (`enabled`, `mode`, `nodeId`, `role`, `draining`, `ready`, `status`) plus storage capabilities.
- When HA is enabled and readiness fails, every non-health API request returns `503 ha_not_ready` with failed check details (no credential material). Single-node (`ha.enabled=false`) always reports ready `mode:"single-node"`.
- **Drain:** set `TINY_TICKETS_NODE_DRAINING=1` (or equivalent config), wait for `/api/health/ready` 503 and LB connection drain, then stop the node. Workers finish their bounded lease batch before exiting.

## 4. Migration, startup, failover and rotation runbooks

### First-time HA migration / schema
1. Take a verified backup of existing `data/` and export/backup every tenant (`bin/tenant-backup` / full tenant export). This issue does **not** add a live migration from JSON/SQLite to PostgreSQL; use backup/restore into fresh PostgreSQL tenant volumes (`bin/tenant-restore --storage-driver=pgsql ...`) if moving an existing single-node install.
2. Provision the PostgreSQL primary/standby cluster behind PgBouncer/cluster endpoint, create the shared control database and one PostgreSQL database per tenant. Configure TLS/SSL mode and credentials via env/secret files.
3. Run the one-off migration admin process **before any node starts** (advisory-locked and idempotent; run once per database, i.e. control DB and each tenant DB):
   ```sh
   TINY_TICKETS_CONTROL_POSTGRES_DSN='postgresql://...' php bin/postgres-migrate
   # dry run without connecting:
   php bin/postgres-migrate --dry-run --json
   ```
   Set `TINY_TICKETS_HA_AUTO_MIGRATE=0` on web/worker nodes so they never race schema migrations. `PostgresSchema` also serializes any non-HA startup migration with a PostgreSQL advisory lock and uses nested savepoints for offline import.
4. Configure shared blob root (RWX volume/object gateway), `TINY_TICKETS_HA_ENABLED=1`, `CONTROL_PLANE=postgres`, `SESSION_STORE=shared`, `BLOB_STORE=shared`, `SHARED_BLOB_ROOT=...`, the same app secret via external secret provisioning, and a unique `NODE_ID` per node. Start nodes; verify `/api/health/live` 200 and `/api/health/ready` 200 on each. Configure LB health check to `/api/health/ready`.
5. Start durable workers (`bin/job-worker --once` cron/systemd or long-lived loops) with distinct worker ids; leases use `FOR UPDATE SKIP LOCKED`/row locks and are safe across nodes. Mail/IMAP agents and report/SLA schedulers remain external single-flight workers, not embedded in web nodes.

### Failover / reconnect
- PgBouncer/cluster endpoint handles primary failover; nodes reconnect with bounded connect retry/backoff (`connectAttempts/connectBackoffMs`), statement/lock/idle timeouts and stale-connection detection.
- Serialization failures/deadlocks (`40001`, `40P01`) and transient connection errors are retried by `PostgresConnection::transaction` with bounded exponential backoff; application errors are never retried. Failed transactions roll back cleanly; jobs/outbox remain idempotent so reconnect/failover cannot duplicate emails/events or double-execute actions.
- Fencing/split-brain prevention is owned by the PostgreSQL HA orchestrator (Patroni/repmgr/etcd/Consul or managed service); never promote a second primary manually without fencing the old one. Backups/PITR run against the primary/standby per normal PostgreSQL tooling; Tiny Tickets tenant backups remain portable logical exports.
- Schema upgrades: stop new traffic/drain nodes, take backup, run `bin/postgres-migrate` once, roll nodes, run verification smoke checks; no concurrent startup migration race.

### App-secret rotation in HA
1. Drain nodes and stop workers/agents; take a database backup.
2. Run `php bin/rotate-app-secret --new-secret=...` against the **shared** control plane once (or provide new secret atomically to all nodes). Because secrets live in the shared control database, all nodes must use the same new secret before re-entering the LB.
3. Start nodes with the new secret (external secret manager/env), verify readiness and OIDC/provider/federation flows; old `ttapp_` tokens and HMAC links are invalid. Never run different app secrets on nodes sharing a database.

## 5. Concurrency and idempotency hardening

- **PostgreSQL document/collection mutations:** `PostgresDocumentStore::mutate`/`mutateTenant` run in transactions that lock existing document rows with `SELECT ... FOR UPDATE` where available and take an in-process advisory transaction lock (`pg_advisory_xact_lock(hashtext(...))`) per document/tenant collection before read-modify-write, preventing cross-node whole-document/collection lost updates even when the row does not exist yet. `saveCollectionRow` locks per tenant/table around delete/seq/insert. Atomic sequence counters stay inside the locked document/table transaction.
- **Transactions/isolation:** `PostgresConnection` accepts configurable isolation (`serializable` for HA control plane), retries transient/serialization/deadlock errors up to a bounded count with exponential backoff, supports nested savepoints for offline import/restore and sets statement/lock/idle-in-transaction timeouts.
- **Jobs/outbox:** `PostgresJobRepository` uses `SELECT ... FOR UPDATE SKIP LOCKED` leases; tenant `JsonJobRepository` documents are serialized by advisory document locks in shared PostgreSQL; outbox/mail lease updates are transactional; idempotency keys prevent duplicate enqueue and handlers are at-least-once/idempotent repairs. Report/SLA/archival workers use bounded batches and reclaimed expired leases.
- **Sessions:** `SharedSessionHandler` stores serialized existing session payload (user id/active tenant/CSRF only) in the shared control store (`shared_sessions.json`) with expiry/GC/revocation; multiple nodes share login state. Session cookie signing/ID validation is PHP-native strict mode + shared handler; no user secrets are stored in sessions.
- **Rate limits/throttles:** login throttle (`rate_limits.json`), tenant API/SCIM per-minute buckets (`tenant_rate_limits.json`) and quotas use shared control-store mutations in HA, so limits are cluster-wide rather than per node.
- **Idempotency:** provider gateway receipts (`provider_idempotency.json`), app/agent idempotency keys and webhook/job dedupe remain tenant-scoped in shared databases; a reconnecting/failover node cannot duplicate a committed idempotent mutation.

## 6. Skywriter control-plane HA contract (#103)

Tiny Tickets core supports a **single-writable-leader** Skywriter control plane (never multi-master or active-active cross-region writers). Core stores only bounded metadata/contracts, projections and validation; PostgreSQL HA, leader election, quorum, Patroni/repmgr/equivalent failover and fencing ownership remain external.

- **Topology and configuration:** `skywriter_settings` adds non-secret `haMode` (`single`/`leader_standby`), bounded allowlisted HTTPS `failoverEndpoints` (max 3, no credentials/query/fragment) and `readReplicaMaxLagSeconds` (staleness threshold). Prefer a cluster/proxy endpoint as `baseUrl`; optional fallback endpoints must be allowlisted and are tried within bounded retry/attempt limits with the same correlation/idempotency headers so failover/reconnect retries do not duplicate mutations. Provider calls/callbacks carry `X-Skywriter-Leader-Epoch`, `X-Skywriter-Fencing-Token` and contract version headers.
- **Projection and readiness:** `GET /api/skywriter/control-plane` and overview/settings expose leader node/state, monotonic leader epoch/fencing token, quorum size/healthy nodes, bounded node roles/states, replication lag/readiness, last failover/leader change and fenced state. `ready` allows writes; `degraded` reports lag while the leader remains writable; `fenced`, `no_leader` and `quorum_loss` report safe errors and block Skywriter writes/leases/coordination and provider callbacks while overview/reporting reads stay available. Refresh/failover/fence/unfence actions require platform authority and are audited (`control_plane.*`); local mock simulates degraded/quorum-loss/no-leader/fenced and failover.
- **Leader epoch and fencing:** failover increments the leader epoch and rotates the fencing token. Operations and leases record the acquiring epoch/token; callbacks and lease renewal with an older epoch/token are rejected (`409 stale_leader_epoch`/`stale_fencing_token`) and audited, and old leases are expired/invalidated. Site/host records carry `fenced`/`fencingEpoch`/`fencingReason` with platform fence/unfence actions (optional approval gates); stale site-cell heartbeats/sync/relay, observed/operation callbacks and host actions against fenced resources are rejected (`409 site_fenced`/`host_fenced`). No direct host control is performed in core.
- **Read replicas:** stale/out-of-date replicas serve overview/reporting reads only and are marked stale above the threshold; writes, leases, sessions, idempotency and coordination always target the leader/primary. Core does not enable automatic read/write splitting.
- **Runbook:** keep one writable PostgreSQL/control leader behind PgBouncer/cluster endpoint with a single managed failover/fencing owner (Patroni/repmgr/managed service); never promote a second primary without fencing the old leader. On quorum loss/no-leader, stop writes, verify quorum/fencing owner and recover; on failover, verify new leader epoch/fencing token, health/readiness and provider callback acceptance; restore backups/tenant backups per normal tooling. Never claim multi-master/active-active database support. Offline migration `bin/migrate-skywriter-ha-fencing` rewrites current-generation fleet/operation/lease JSON fields idempotently. See [`skywriter.md`](skywriter.md) §13.

## 7. Compatibility and verification

- HA disabled is the default: existing single-node JSON/SQLite/PostgreSQL storage, native PHP sessions, local blobs and all existing tests remain unchanged. No existing data/bundle format changed; no offline migration is required for single-node deployments.
- PHP tests cover shared session handler behavior across two nodes, shared login throttle/rate-limit counts, shared job single-flight/reclaim, shared blob storage (attachments/Doc Drawer/cold archive) across two nodes, HA readiness rejection of local JSON/SQLite/control/session/blob configuration, ready/draining topology checks, HA storage configuration refusal, `/api/health/live`/`ready` and `503 ha_not_ready` request gating, PostgreSQL transient/retry behavior and the `bin/postgres-migrate --dry-run` admin process. PostgreSQL-specific concurrency timeout/retry and existing repository contracts run against PostgreSQL when `TINY_TICKETS_TEST_POSTGRES_DSN` and `pdo_pgsql` are configured.
- Single-node vs HA capability reporting: `/api/health` exposes `ha` summary and per-tenant storage capabilities; `/api/health/ready` is the authoritative multi-node readiness contract. See [`storage.md`](storage.md), [`jobs.md`](jobs.md), [`platform-shell.md`](platform-shell.md), [`security.md`](security.md) and [`install.md`](install.md).
