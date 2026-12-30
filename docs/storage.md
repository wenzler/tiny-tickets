# Tenant-isolated storage, blobs, backup and restore

> Multi-node HA deployments use a shared PostgreSQL primary/control plane, shared session handler, shared throttles/rate limits/jobs/outbox and a shared blob root/object-gateway adapter; readiness rejects node-local JSON/SQLite/native-session/local-blob configurations. See [`ha-operations.md`](ha-operations.md) for topology, configuration, migration, failover and concurrency hardening.

Tiny Tickets uses a **platform control plane above physically isolated tenant volumes**. A tenant is a hard legal and operational boundary: its documents, blobs, archives, jobs, outbox, mail queues and app data live in one tenant-owned storage volume. There is no shared multi-tenant SQLite or PostgreSQL database and no global `TINY_TICKETS_STORAGE` switch.

## Control plane vs tenant volumes

```text
data/                                  # local control plane (JSON only)
  tenants.json                         # tenant registry, domains, branding, encrypted storage profiles
  secrets.json                         # platform identities, password hashes, app secret (0600)
  rate_limits.json                     # sign-in throttle buckets
  jobs.json                            # platform/global jobs only (tenant jobs live in tenant volumes)
  tenants/
    <tenantId>/                        # default JSON tenant volume (or SQLite/PG volume location)
      tickets.json, groups.json, ...   # core kernel tenant documents
      apps/<appId>/                    # app-owned documents (events.json, event_inbox.json, ...)
      blobs/<appId>/attachments/       # attachment blobs (tiny_tickets default)
      blobs/<appId>/drawer_blobs/      # Doc Drawer content-addressed blobs
      blobs/core/cold_archive/         # stage-2 cold archive packages
      jobs.json                        # tenant-runtime jobs
      outbox.json, mail_queues.json    # tenant mail/outbox state
      user_notifications.json          # per-user in-app notification inbox state
      archive/<appId>/<year>/*.json... # yearly archive partitions (app namespace)
```

The control plane stores only platform records (`tenants.json`, `secrets.json`, `rate_limits.json`, platform jobs and control metadata). Tenant business data, blobs, archives and tenant-runtime jobs never live in the control directory. Every repository query and mutation is tenant-scoped, and tenant deletion removes the tenant volume, blobs, cold archives, jobs and tenant-bound users while leaving other tenants and platform identities intact.

### Tenant storage profiles

Each tenant record carries a storage profile managed by `TenantStorageService` / `TenantStorageRouter`:

- `driver`: `json` (per-tenant directory), `sqlite` (per-tenant SQLite database file) or `pgsql` (dedicated per-tenant PostgreSQL database/connection).
- `region` / `blobRegion`: deployment labels for the tenant volume and blob area.
- `configEncrypted`: AES-256-GCM encrypted backend configuration (filesystem path, PostgreSQL DSN/host/port/dbname/user/password, blob path/cold path/endpoint/bucket). Credentials are write-only: APIs return only the public summary (`driver`, `region`, `blobRegion`, `state`, `configured`, `hasCredentials`, `blobConfigured`, `defaultVolume`, `blobStore`, `appBindings`) and never return DSNs, passwords or encrypted config.
- `state`: `active` (inactive tenants are hidden from the public tenant directory).

APIs: `GET/PUT /api/tenants/{id}/storage`, `POST /api/tenants/{id}/storage/test` (tenant administrators with `core:admin.storage` for their assigned tenants; platform administrators for any tenant) and the platform control aliases under `/api/control/tenants/{id}/storage`. The tenant UI is **Administration -> Storage** (`#/admin/storage`).

Changing the effective backend or volume path starts a **fresh tenant volume** and never migrates data. The API requires `confirmStorageReset: true` and returns `409 storage_reset_confirmation_required` otherwise; the old volume is purged only after the candidate profile probes successfully. Take a tenant backup first and restore into a fresh tenant volume to move or upgrade data.

### Per-app bindings and app namespaces

Each tenant storage profile has a default volume, a tenant blob store and optional `appBindings` keyed by app id. By default app-owned documents live in `apps/<appId>/` inside the tenant volume and blobs in `<blob base>/blobs/<appId>/`; core kernel documents stay at the tenant root. An app binding may override the record backend (`driver`, `path`, `dsn`/host/port/dbname/user/password) and/or the blob location/region (`blobPath`, `blobRegion`, `blobEndpoint`, `blobBucket`, `coldPath`). A binding with only blob fields keeps the default record volume and overrides only blobs. Every binding belongs to exactly one tenant; a shared database means shared by apps of that tenant, never shared across tenants.

APIs expose only public summaries (`defaultVolume`, `blobStore`, `appBindings` with driver/region/blobRegion/recordOverride/configured/hasCredentials/blobConfigured); credentials remain encrypted and write-only. Changing a record binding/volume path requires `confirmStorageReset: true` and starts a fresh volume. Passing `null` for an existing app id removes that app binding. Tenant backup/restore/delete operates over the default volume plus every app binding (documents, blobs, cold archives and tenant jobs).

`TenantStorageRouter`, `SqlCollectionCatalog`, `PostgresSchema`, `JsonLayoutMigrationService` and `TenantDeletionService` derive app file/prefix/archive-type routing, SQL collection specs, layout-migration files and deletion file lists from registered `AppRuntimeProviderInterface` providers (`src/Apps/*AppProvider.php`) instead of kernel per-app lists. Each provider declares its persistent documents once through `documents()` / `AppDocumentDefinition` (tenant JSON file, app or core namespace, optional SQL table/columns/high-volume flag, archive type, deletion and migration inclusion); `AbstractAppRuntimeProvider` derives the legacy metadata accessors from those descriptors and `AppRuntimeRegistry::validate()` rejects duplicate document ownership, invalid descriptors, missing manifest providers and archive/descriptor drift at startup. `app_provider_endpoints.json` stores encrypted per-tenant remote provider endpoints and `federation_peers.json` stores explicit connected-installation peer records (outbound credentials encrypted; inbound trust bound to an app credential); both are excluded from exports/clones/backups while being purged on tenant deletion and rewritten by app-secret rotation. `federation_external_references.json` stores tenant-scoped cross-install references (opaque remote ids and safe cached projections; exported in full bundles with local owner remapping) and `provider_idempotency.json` stores bounded gateway idempotency receipts for mutating provider operations (operational-only, excluded from exports, purged on deletion). `TenantStorageRouter` also exposes app-aware operations (`readTenantApp`/`mutateTenantApp`/`tenantAppFileExists`, `tenantAppDirectory`, `tenantBlobDirectory($tenantId, $appId)`, `appStorageSummary`) and `AppContextService` builds `TenantContextDTO`/`AppContextDTO` from the tenant record, app manifest and effective grants. `standalone_auth_codes.json` and `standalone_auth_refresh.json` hold hashed one-time standalone authorization codes and rotating refresh tokens (bounded; operational-only, excluded from exports/clones/backups, read-only rejected, purged on tenant deletion). `identity_federation_replay.json` stores hashed single-use assertion replay keys for identity federation (#89; bounded, operational-only, excluded from exports/clones/backups, purged on deletion); `shared_sessions.json` stores HA shared PHP session payloads (user/active tenant/CSRF only; bounded with lazy expiry cleanup, operational-only in the shared control store and never exported); trusted provider metadata/write-only encrypted secrets live in `auth_config.json#/identityFederation` with export/clone disabling federation and clearing secrets. `events.json` and `event_inbox.json` are app-owned namespace documents. App modules declare their storage namespace/migrations, provider/consumer scopes, events and frontend/API mount metadata in `config/plugins.json` and implement `AppModuleInterface` through `AppModuleContractTrait`; cross-app calls use provider contracts with local/remote adapters and tenant-scoped app event outbox/inbox (`AppEventService`), with consumer inboxes stored in the consumer app namespace and domain mutations emitting declared events. The platform control plane is behind `PlatformControlClientInterface`: local JSON is the single-node bootstrap implementation, while HA mode uses `PostgresPlatformControlClient`/`PostgresDocumentStore` over the shared PostgreSQL control database (#90). `PostgresDocumentStore` serializes document/collection mutations with row locks and advisory transaction locks, and `PostgresConnection` supports bounded connect/serialization retry, configurable isolation and statement/lock/idle timeouts; one-off schema migration is `bin/postgres-migrate`.

### Blob storage

Blob storage is part of the tenant storage profile, not a shared global directory:

- attachments (`AttachmentStorage`) live under `<tenant blob directory>/attachments`;
- Doc Drawer content-addressed blobs (`DrawerStorage`) live under `<tenant blob directory>/drawer_blobs`;
- stage-2 cold archive packages (`LocalColdArchiveProvider`) live under `<tenant blob directory>/cold_archive` by default (or `blob.coldPath` when configured);
- exports and tenant backups read blobs through the owning tenant id only. There is no legacy/shared attachment fallback reader.

`blobPath` can point to a region-specific filesystem path; `blobRegion`, `blobEndpoint` and `blobBucket` are stored as profile metadata for object-storage adapters. Relative paths resolve under the control data directory. Tenant deletion removes the tenant blob directory, default/app configured `coldPath` directories and cold archive packages across all bindings.

## Tenant realm resolution and authentication

The tenant is resolved **before authentication** by `TenantResolver` in this priority order:

1. explicit `/t/<slug>/...` path prefix (the front controller routes `/t/<slug>/api/...` to the app and keeps the prefix in the SPA API base);
2. configured host/domain binding (`tenants.json` `domains`) or tenant slug subdomain (`<slug>.<host>`);
3. `tenant` / `tenantSlug` query parameter or login request body;
4. shared-host login selector listing public tenants from `GET /api/auth/tenants`.

`GET /api/auth/session` returns pre-auth tenant branding (`companyName`, `tenant.slug/name/brandColor/logoUrl/loginMessage/domains`, enabled modules) without exposing tenant business data. Duplicate email addresses are allowed across tenants; login resolves the user inside the selected tenant (or rejects ambiguous shared-host logins with `401 invalid_credentials`). Sessions are path-scoped for `/t/<slug>/` realms and reject cross-tenant session use; platform principals can switch only to tenants covered by their tenant-administrator grants (compatibility masters can switch to any tenant).

Platform control-plane APIs live under `/api/control/...` and are rejected with `403 realm_mismatch` when called under a tenant path or tenant query realm. Tenant APIs remain under `/api/...` in the resolved tenant realm.

## Per-tenant SQLite and PostgreSQL volumes

SQLite and PostgreSQL are **per-tenant backends**, selected per tenant profile:

- **SQLite**: each tenant gets its own database file (default `<tenant volume>/storage.sqlite`). The file uses the existing relational schema (dedicated tables, indexes, FTS5 ticket/archive search, transactions, WAL, atomic sequences/outbox leases, read-only mode). Opening a tenant SQLite volume in writable mode initialises/updates its schema; read-only mode opens it read-only.
- **PostgreSQL**: each tenant gets its own database/connection configured in the tenant profile (`dsn` or `host`/`port`/`dbname`/`user`/`password`/`sslmode`). The database uses JSONB payloads, typed columns, monthly RANGE partitions for tickets/changes/problems/service_requests, yearly LIST partitions for archive_records, GIN tsvector search and `FOR UPDATE SKIP LOCKED` job leases. Credentials are encrypted at rest and redacted from errors (`PostgresConnection::sanitizeMessage`).
- **JSON**: default dependency-free per-tenant directory volume; suitable for small/demo/test deployments. JSON mutations rewrite one tenant document under a lock; archives are yearly files under the tenant volume.

`TenantStorageRouter` dispatches control documents to the local JSON control store and all tenant operations to the tenant's own volume. `capabilitiesForTenant($tenantId)` (returned in `/api/auth/context` `storage`) reports the active tenant backend's capabilities (`driver`, `tenantScopedTree`, `archivePartitions`, `transactions`, `multiWriter`, `fullTextHistorySearch`, `materializedReadModels`). Services/repositories do not branch on backend internals; SQL fast paths are used only when the tenant volume supports indexed record operations (`supportsRecordStoreForTenant`).

### Scoped search contract

Ticket search is shared across JSON, SQLite and PostgreSQL through `TicketFilterDTO`, `TicketService::buildFilter()` and `RecordStoreInterface::searchTickets()`:

- default scope is the caller's tenant + permission scope over active records; term search defaults to the recent active window (`searchRecentDays`, default 90 days);
- structured filters use indexed columns or bounded candidate filters; pagination has deterministic tie-breakers;
- exact reference/id lookup (`INC-000123`, `tkt_...`) bypasses the recent window and searches active + archived records;
- term search splits query text into up to 12 lowercase tokens requiring all tokens; SQLite uses FTS5, PostgreSQL uses tsvector/GIN, JSON uses bounded substring matching;
- historical/archived term search requires bounded `from`/`to` dates (`archived=include|only`), rejects unbounded requests with `422 validation_failed`, and enforces `searchMaxRangeDays`;
- reporting pushdown (`ReportingQueryService`) uses the tenant SQL volume when available and the same filter semantics on JSON.

## Multi-node HA storage and failover (#90)

HA mode is opt-in via `config/config.php` `ha` environment settings (`TINY_TICKETS_HA_ENABLED`, `CONTROL_PLANE=postgres`, `SESSION_STORE=shared`, `BLOB_STORE=shared`, `SHARED_BLOB_ROOT`, PostgreSQL control DSN/retry/timeouts). It uses one shared PostgreSQL primary (plus managed hot standby/fencing) for the control plane and per-tenant PostgreSQL volumes, shared session storage over the control store (`SharedSessionHandler`), shared login throttles/rate limits/jobs/outbox, and a shared filesystem volume or object-storage gateway mounted at `shared_blob_root` for attachments/Doc Drawer/cold archives. Node-local JSON/SQLite control/tenant volumes, native sessions and local blob directories are rejected by `/api/health/ready` (503 `ha_not_ready` on non-health requests) and `TenantStorageService` configuration; single-node JSON/SQLite/PostgreSQL stays unchanged. See [`ha-operations.md`](ha-operations.md) for topology, fencing/failover, migration, backup and app-secret rotation runbooks. `blobPath`/`blobEndpoint`/`blobBucket` object-storage metadata remains on tenant profiles; shared object gateways can mount the same blob layout at `shared_blob_root`.

## Backup, restore and upgrades (no backend migration)

**Backup/restore into a fresh tenant volume is the only supported upgrade or backend-change path.** There is no live/offline database schema migration or backend-to-backend storage migration script.

- **Backup:** `POST /api/control/tenants/{id}/backup` (or `POST /api/tenants/{id}/backup` for the tenant's own administrator) returns a portable `tiny-tickets-tenant-backup` v1 package: `{format, version, createdAt, tenant:{name,slug}, bundle, checksum}`. The bundle is the full tenant export (`TenantTransferService` full mode with attachments and Doc Drawer blobs) and the package checksum is SHA-256 over the canonical bundle JSON. CLI: `php bin/tenant-backup --tenant=SLUG --output=FILE [--data-dir=DIR]`.
- **Restore:** `POST /api/control/tenants/restore` (platform administrator) accepts `{package, options}` where options may include `slug`, `name`, `storage` (driver/config) and `admin` (initial local tenant administrator handover). It verifies format/version/checksum, validates the bundle, creates a **fresh tenant** (optionally configuring its storage profile first), imports all sections with ID/reference remapping, and rolls back the new tenant on failure. CLI: `php bin/tenant-restore --file=FILE [--slug=SLUG] [--name=NAME] [--storage-driver=json|sqlite|pgsql] [--storage-config=JSON] [--admin-email=EMAIL --admin-name=NAME] [--data-dir=DIR]` (admin password via `TINY_TICKETS_TENANT_ADMIN_PASSWORD`).
- **Clean install:** `php bin/install` creates the platform control plane, first tenant and master administrator; `--tenant-dump=FILE` injects a tenant export bundle into the first tenant and `--tenant-backup=FILE` accepts a portable backup package (checksum verified). Optional `--storage-driver`/`--storage-config` configure the first tenant storage profile/app bindings and `--tenant-admin-*` create the initial local tenant administrator handover; `bin/tenant-restore` (or the restore API) remains available to restore additional packages into fresh tenant volumes.
- **Delete:** `POST /api/control/tenants/{id}/delete` / `POST /api/tenants/{id}/delete` requires `confirmSlug` and purges the default tenant volume and every app binding (JSON/SQLite/PG), blobs, cold archives, tenant jobs and tenant users.
- **App-secret rotation:** `php bin/rotate-app-secret --new-secret=HEX64|--generate [--dry-run] [--data-dir=DIR]` re-encrypts storage profile configs and other encrypted tenant/control secrets to a new installation app secret, retains app-credential secret-hash compatibility, invalidates all old `ttapp_` tokens/HMAC links and rolls back on failure. Stop the app and back up `data/` first.

Backups exclude password hashes, API tokens, LDAP bind passwords, app secrets, outbox bodies and runtime jobs; imported local users need a new password set by an administrator. See [`tenant-transfer.md`](tenant-transfer.md) and [`install.md`](install.md).

## Data format migrations vs storage changes

Domain data-format changes still ship explicit offline `bin/migrate-*` scripts (for example `bin/migrate-framework-model` for framework role/team/ownership generations, `bin/migrate-access-grants`, `bin/migrate-drawer-grants`, `bin/migrate-project-grants`, `bin/migrate-knowledge-quality`, `bin/migrate-skywriter-ha-fencing`, `bin/migrate-skywriter-host-maintenance`, governance lifecycle/compliance, CI option lists, approval policy). `bin/migrate-framework-model` uses the control/tenant storage router so per-tenant JSON/SQLite/PostgreSQL volumes are migrated in place, validates before writing, supports `--dry-run`/`--tenant`/`--json`, is idempotent and rolls back applied documents on write failure; it is still a data-format migration, not a backend change. Those scripts rewrite current-generation tenant documents; they are not storage-backend migrations. The old global storage migration tooling (`bin/migrate-storage`, `StorageMigrationService`) and global `TINY_TICKETS_STORAGE`/SQLite/PostgreSQL environment configuration have been removed.

## Acceptance matrix

The PHP suite covers the tenant isolation matrix: JSON/SQLite/PostgreSQL per-tenant volumes, mixed backend configuration, duplicate emails across tenants, domain/path/query/subdomain resolution, pre-auth branding, realm mismatch rejection, per-tenant blob and cold archive isolation, tenant-runtime job placement and scoped dispatch, app namespace/lifecycle preservation, backup checksum rejection, restore into a fresh volume with attachments, tenant deletion cleanup and read-only mode. PostgreSQL application tests run when `TINY_TICKETS_TEST_POSTGRES_DSN` and `pdo_pgsql` are configured; SQLite tests run when `pdo_sqlite` is loaded.

## Data files reference (moved from README)


> Reference material moved from the former README during the #75 documentation cleanup; kept here so no detail is lost.

## Data files reference

Everything is stored in the data directory (`data/` by default). The local JSON control plane keeps only platform files at the root (`secrets.json`, `tenants.json`, `rate_limits.json`, platform `jobs.json`, `skywriter_fleet.json`). Each tenant owns a physically isolated volume (`tenants/<tenantId>/` for JSON, a per-tenant SQLite file or a dedicated PostgreSQL database) containing all tenant documents, `archive/<year>/`, Governance lifecycle/stage-2/review/approval/hold/obligation documents, `counters.json`, tenant `jobs.json`, outbox/mail queues, `attachments/`, `drawer_blobs/`, `cold_archive/` and app namespaces. Stage-2 cold archives default inside the tenant blob area (`cold_archive/`) via `ArchiveStorageProviderInterface`/`LocalColdArchiveProvider`; `TINY_TICKETS_COLD_ARCHIVE_DIR` remains an optional provider root override. Each JSON file is a document with a `version` field and a sibling `.lock` file. Files are written with mode `0660`; `secrets.json` is restricted to `0600` on POSIX hosts. See [`docs/storage.md`](storage.md).

The table below lists `secrets.json`, `tenants.json`, `rate_limits.json`, platform `jobs.json` and `skywriter_fleet.json` at the data root; all other files live inside `tenants/<tenantId>/` (app-owned files under `apps/<appId>/`).

| File | Contents |
| --- | --- |
| `secrets.json` | Application secret and user database with role assignments, auth source/external id and hashed API tokens (not web-served). |
| `jobs.json` | Platform/global durable job queue in the control plane; tenant-runtime jobs live in each tenant volume (`tenants/<tenantId>/jobs.json` or the tenant SQL volume) with redacted payloads, leases, attempts/backoff, results, errors and idempotency keys. Not exported in tenant bundles; tenant jobs purged on cascade deletion. |
| `tenants.json` | Tenant registry: id, name, slug, support email, timezone, brand colour, domains, logo URL, login message, encrypted storage profile, timestamps. |
| `skywriter_fleet.json` | Platform-scoped Skywriter fleet records: control-plane HA projection (`control_plane` key, `SkywriterControlPlaneDTO`: cluster/HA mode, leader node/epoch/fencing token, quorum/nodes, readiness, replication lag, fencing/failover metadata; no credentials), platform self-healing policies (`healing_policies` key, `SkywriterHealingPolicyDTO`) and kill switch (`healing_kill_switch` key: enabled/reason/updatedBy/updatedAt), sites (`SkywriterSiteDTO` with `fenced`/`fencingEpoch`/`fencingReason`), site cells (`SkywriterSiteCellDTO`, `site_cells` key: site binding, role/protocol/autonomy mode/status/rotation/upstream/snapshot targets/capabilities/shared scopes/secret-ref IDs only, heartbeat/reconcile/relay metadata), signed site snapshots (`SkywriterSiteSnapshotDTO`, bounded `site_snapshots` per site: generation/digest/site/validity/signature metadata and safe manifest, no key material), clusters (`SkywriterClusterDTO`), KVM hosts (`SkywriterKvmHostDTO` with desired/observed lifecycle split, observed facts, nullable `iloUrl` Integrated Lights-Out management URL, `fenced`/`fencingEpoch`/`fencingReason`, #104 maintenance window/drain state/timeout/timestamps/reason, replacement history, `hostEpoch` and optional CMDB `ciId`), host images (`SkywriterHostImageDTO`), host configurations (`SkywriterHostConfigDTO`), storage clusters (`SkywriterStorageClusterDTO`), storage pools (`SkywriterStoragePoolDTO`), fabric profiles (`SkywriterFabricProfileDTO`), networks (`SkywriterNetworkDTO`), subnets (`SkywriterSubnetDTO`), platform/site alert rules (`alert_rules` key, `SkywriterAlertRuleDTO`), bounded platform/site alert projections (`alerts` key, `SkywriterAlertDTO`, default max 500), one-time hashed site/host enrollment tokens (`enrollments` key, `SkywriterSiteEnrollmentDTO`: site/target binding, SHA-256 token hash + non-secret `swjoin_` prefix marker, TTL/uses/status/revocation/certificate metadata) and certificate/key identity metadata (`identity_credentials` key, `SkywriterCredentialIdentityDTO`: target type/id, site, enrollment link, certificate serial/fingerprint/subject/issuer/notBefore/notAfter, secret-ref/key reference, rotation serial/timestamps/status/revocation reason, no private keys or secret values). Stores per-host ILO links/checksums/non-secret source URLs/network config, bounded alert metadata and hashed enrollment/identity metadata only (no credentials, secrets, private keys, raw tokens or raw high-frequency metrics). Platform infrastructure records only: never stored in tenant volumes, never exported/cloned/deleted with tenants; tenant projections are allowlisted/redacted read-only views. Platform infrastructure records only: never stored in tenant volumes, never exported/cloned/deleted with tenants; tenant projections are allowlisted/redacted read-only views. |
| `groups.json` | Support groups: id, tenantId, name, code, description, email, routing strategy/cursor, active flag. |
| `assets.json` | Configuration items (services, software, servers): ITIL attributes, type-specific fields, lifecycle status and decommission record. |
| `changes.json` | Change requests: classification, plans, schedule window, affected `assetIds`, workflow status, approval/implementation/cancellation fields and audit events. |
| `change_templates.json` | Tenant change templates / standard change models: defaults, prefilled plans, optional weekly UTC schedule, `preApproved`, active flag and version. |
| `change_calendar_windows.json` | Change freeze/blackout and maintenance windows: name, type, UTC start/end, description, optional CI ids and active flag. |
| `releases.json` | Releases/deployments: `REL-...` reference, name/version, owner/support group, status, UTC planned window, optional maintenance window, linked changes, go/no-go checklist, actual start/end, outcome (`deployed`/`rolled_back`/`failed`), notes, rollback reason, verification result, linked incidents and audit events. |
| `feedback.json` | Post-closure CSAT invitations/responses: ticket snapshot, status, expiration, score, resolved flag, comment, contact consent and submission timestamp. |
| `pirs.json` | Post-incident reviews: linked incident, status, summary, timeline notes, root cause, what went well/poorly, lessons learned, facilitator and publish date. |
| `improvement_actions.json` | Continual improvement register: source, owner, priority, status, due date, benefit, progress notes and completion timestamp. |
| `problems.json` | Problem records: statement, category, priority, owner/group, linked incidents/changes/CIs, workaround, root cause, resolution notes and timeline events. |
| `service_requests.json` | Service request records: catalogue item, requester, approval/fulfilment state, notes, pricing/quantity/product snapshot metadata and timeline events. |
| `work_plaza_products.json` | Work Plaza-owned user product/subscription inventory: offering/product key, active/removed status, quantity, pricing lines, source/removal request references, removal catalogue mapping, canonical ownership (`ownerId`/`ownerTeamId`/`sharedWith`), lifecycle timestamps and manager adjustment events; `bin/migrate-framework-model` adds canonical ownership fields from `userId`/team/share data offline. |
| `sale_sail_companies.json` | Sale Sail isolated prospect companies: name, website, industry, location/contact fields, status/source, standard ownership (`ownerTeamId` and `sharedWith` team shares), Tiny Tickets converted organisation id and timestamps. |
| `sale_sail_contacts.json` | Sale Sail isolated prospect contacts: company link, name, email/phone/title, notes, source, standard ownership (`ownerTeamId` and `sharedWith` team shares) and Tiny Tickets converted contact id. |
| `sale_sail_campaigns.json` | Sale Sail campaigns: name, product/portfolio, call context, owned call script, info materials, info-package email template, key messages, objection handling and timestamps. |
| `sale_sail_leads.json` | Sale Sail leads: campaign link, company profile (industry, employees, turnover, profit trend, key people), contact fields, personal company/contact notes, call-script override, referrer fields, source/status/rating, standard ownership (`ownerId`/`ownerTeamId`/`sharedWith`), value/currency (EUR default), call reason/interest/needs, timeline/budget, current solution/incumbents, stakeholders, notes, next step, next-action type/time, best call time, call attempts, do-not-call flag, callback timestamp, checklist state, converted Tiny Tickets links and contact timestamps. |
| `sale_sail_opportunities.json` | Sale Sail opportunities: optional lead link, company/contact, stage, amount/currency, probability, expected close, standard ownership (`ownerId`/`ownerTeamId`/`sharedWith`), checklist state, win/loss reason, closed timestamp and converted Tiny Tickets customer/contract links. |
| `sale_sail_offers.json` | Sale Sail offer snapshots: mandatory opportunity link (lead derived), title, offer type (`preliminary`/`formal`), amount/currency, status (`draft`/`pending_approval`/`changes_requested`/`prepared`/`sent`/`accepted`/`declined`/`superseded`), customer-facing wording (`bodyText`), internal notes, approval submit/decision actor/time/note, sent timestamp/actor and linked mail message/thread ids, owning team (`ownerTeamId`), with PDF attachments stored through the shared attachment store (`sale_sail_offer`) and shown as price history on lead and opportunity workspaces. |
| `sale_sail_activities.json` | Sale Sail calls, emails, info emails, offerings, follow-ups, meetings, notes, tasks and onboarding tasks: lead/opportunity links, subject/body, direction, due/completed timestamps, owner, source and external Message-ID dedupe key. |
| `sale_sail_mail_threads.json` | Sale Sail CRM mail conversation threads: subject, lead/opportunity/company/contact links, standard ownership (`ownerId`/`ownerTeamId`/`sharedWith`), last-message time/count and timestamps. |
| `sale_sail_mail_messages.json` | Plain-text Sale Sail mail messages (`bodyText` only, no HTML): thread/account/sender/recipient fields, RFC `messageId`/`inReplyTo`/`references`, owner and `ownerTeamId`, draft/queued/leased/sent/failed/received state, lease/attempt/error/delivery timestamps and source. |
| `sale_sail_mail_settings.json` | Typed tenant Sale Sail mail policy (`AppSettingsDefinition sale_sail_mail_settings`): default shared sender account id, explicit allowed inbound domains, unknown-sender policy (`create_lead`/`ignore`), mail sharing mode (`owner_only` default, `team_shared`, `tenant_view_all`), audit/update actor/time. |
| `sale_sail_mail_agents.json` | Sale Sail mail-agent heartbeat records (agent name/version/accounts/last seen); operational only, never exported. |
| `skywriter_healing_policies.json` | Tenant-scoped self-healing policy overrides (`SkywriterHealingPolicyDTO`): scope tenant/project, mode, target resource types, trigger/action rules, shadow/dry-run flags, max attempts, cooldown, action window limits, blast-radius limit, maintenance suppression window, escalation target, optional incident creation and audit actor/timestamps; includes no secrets/commands. Exported/cloned with project scope IDs remapped; platform/site/cluster/host policies remain in platform `skywriter_fleet.json` and are excluded from tenant exports; purged on tenant deletion. |
| `skywriter_healing_actions.json` | Bounded operational tenant self-healing action history (`SkywriterHealingActionDTO`, default max 500): policy/resource/trigger/action/status/reason, fingerprint, attempts, plan/operation/approval/incident links, observed generation/host epoch, evaluation id and timestamps. Operational-only, excluded from tenant exports/clones, purged on tenant deletion; no secrets/raw logs. |
| `skywriter_rollouts.json` | Bounded operational tenant rolling-upgrade rollout records (`SkywriterRolloutDTO`): source/target image/config, strategy/status/scope/ordering, batch/concurrency/drain/window/threshold/gate settings, preflight checks, ordered host/batch progress, plan links/counters/errors and timestamps. Operational-only, excluded from tenant exports/clones and purged on tenant deletion; platform fleet/config records stay in `skywriter_fleet.json` and no secrets/raw logs are stored. |
| `skywriter_backup_policies.json`, `skywriter_replication_policies.json`, `skywriter_restore_points.json`, `skywriter_recovery_plans.json` | Tenant/project backup, one-way replication, restore-point and recovery-plan metadata (platform/site-scoped equivalents live in `skywriter_fleet.json` `backup_policies`/`replication_policies`/`restore_points`/`recovery_plans`). Tenant-scoped records export/clone with project/policy/restore-point/secret-ref remapping and platform records excluded; no secret values or backup payloads. |
| `skywriter_recovery_runs.json` | Bounded operational tenant recovery run history (backup/replication/verify/drill/failover/failback/restore): plan/restore-point/operation/approval links, status, RPO/RTO/checks/error metadata and timestamps; excluded from tenant exports/clones and purged on deletion; no secrets/raw logs. |
| `skywriter_alert_rules.json` | Tenant/project scoped alert rules (`SkywriterAlertRuleDTO`): scope/scopeId/site, metric/comparator/threshold/duration, severity, enabled/maintenance suppression flags, optional incident/task projection and notification role identifiers; platform/site rules live in `skywriter_fleet.json` and are excluded. Tenant rules export/clone with project scope IDs remapped; no secrets or raw metrics; purged on tenant deletion. |
| `skywriter_alerts.json` | Bounded operational tenant alert projections (`SkywriterAlertDTO`, default max 1000): rule/scope/site/resource/metric/value/threshold/severity/status, dedupe fingerprint, summary/details, lifecycle timestamps/acknowledger/suppression/resolution reasons, CI/service/incident/task/plan links. Operational-only, excluded from tenant exports/clones and purged on deletion; no raw metrics or secrets. |
| `skywriter_settings.json` | Typed tenant Skywriter provider settings (`AppSettingsDefinition skywriter_settings`): provider mode (`local`/`http`), HTTPS base URL, allowed provider hosts, TLS verification, mounted `mtlsCertPath`/`mtlsKeyPath`/`caCertPath` locators (absolute paths, cert/key pair validated), timeout/response-size/retry bounds, billing mode (`disabled` default/`showback`/`chargeback` with explicit `billingAckFinanceReview` acknowledgement required before enabling), `deploymentMode` (`development`/`production`, production requires platform-admin enablement and passing metadata readiness gates) and #13/#69 acknowledgement flags; audit/update actor/time; no secret values or certificate/key contents. |
| `skywriter_rate_cards.json` | Tenant-scoped Skywriter metered rate cards (`SkywriterRateCardDTO`): tenant/project/site scope with validated project/site refs, data-driven resource class/metric, token/currency pricing lines (amount, cadence, currency rule, priority, included quantity, effective dates, increasing tiers), active flag, maker-checker `approvalState`/approval refs and actor/timestamps; secret/PEM/duplicate-line/bad-date input rejected, approval internals stripped and fresh approvals queued on export/clone, purged on tenant deletion; no payment credentials or prices in code. |
| `skywriter_billing_accounts.json` | Tenant-scoped metadata-only billing accounts (`SkywriterBillingAccountDTO`): safe customer organisation/contract/project references, cost center, billing contact reference, ISO currency, statement cadence/status and actor/timestamps; payment card/bank/secret fields rejected, references remapped on export/clone, purged on tenant deletion. |
| `skywriter_invoice_drafts.json` | Tenant-scoped deterministic invoice drafts (`SkywriterInvoiceDraftDTO`): billing account, period, status (`draft`/`pending_approval`/`approved`/`exported`/`void`), line items from usage rollups × approved rate cards with tier breakdown/included quantity/rate-card/source-rollup provenance, credits/adjustments/tax notes, token/currency totals, snapshot hash, `regeneratedFrom`, external ERP reference, approval/export/void actor metadata and timestamps; metadata-only exports (no payment credentials/logs), approval internals stripped and references/rollups remapped with fresh approval on export/clone, purged on tenant deletion. |
| `skywriter_operations.json` | Tenant-scoped Skywriter operations (`SkywriterOperationDTO`): type, site/resource link, status, desired/observed generation, provider status/operation id, idempotency key, requested actor, acquiring `leaderEpoch`/`fencingToken`, safe input/result, error and timestamps; full export/clone remapped, purged on tenant deletion. |
| `skywriter_observations.json` | Tenant-scoped observed-state projections (`SkywriterObservationDTO`): operation/site/resource links, desired/observed generation, state, provider status, bounded safe observed facts, last error/observed time; full export/clone with operation-id remapping, purged on tenant deletion. |
| `skywriter_callback_receipts.json` | Bounded (default 500) Skywriter provider callback idempotency receipts: scope, idempotency key, payload hash, correlation id, safe result summary, received timestamp and actor label (no raw payload/secrets); operational-only, excluded from tenant exports/clones, purged on tenant deletion. |
| `skywriter_plans.json` | Tenant-scoped durable multi-step plans (`SkywriterPlanDTO`/`SkywriterPlanStepDTO`): data-driven type/status, site/resource scope, desired generation, approval/lease/epoch refs, safe input/result, maintenance window, bounded steps with key/type/sequence/dependsOn/target/operation link/attempts/timeout/retry/compensation link/checkpoint/result/error and timestamps; bounded per tenant (`plans.maxPlansPerTenant`), operational-only, excluded from tenant exports/clones, purged on tenant deletion. |
| `skywriter_volumes.json` | Tenant-scoped storage volumes (`SkywriterVolumeDTO`): storage pool/site link, size GiB, IOPS, encryption, source volume/snapshot clone references, status/provider status, desired/observed generation, safe timestamps; full export/clone with source ID remapping, purged on tenant deletion. |
| `skywriter_snapshots.json` | Tenant-scoped volume snapshots (`SkywriterSnapshotDTO`): volume link, size GiB, status/provider status, generation and timestamps; snapshot `volumeId` remapped on clone/import; purged on tenant deletion. |
| `skywriter_quotas.json` | Tenant-scoped quota intent (`SkywriterQuotaDTO`): resource type/limit/site/status/provider status, live current usage computed from volumes/snapshots/IP allocations; exported/cloned, purged on tenant deletion. |
| `skywriter_ip_allocations.json` | Tenant-scoped IP allocation intent (`SkywriterIpAllocationDTO`): subnet/network link, address, resource link, label, reserved/allocated/released status, provider status, generations/release time; exported/cloned, purged on tenant deletion. Cross-tenant uniqueness remains an external IPAM/control-plane responsibility in stage 1. |
| `skywriter_network_acls.json` | Tenant-scoped network ACL intent (`SkywriterNetworkAclDTO`): network link, direction/action/protocol, CIDR, port range, priority, security-group context, enabled flag, provider status/generation; exported/cloned, purged on tenant deletion. |
| `skywriter_vm_specs.json` | Tenant reusable VM specifications (`SkywriterVmSpecDTO`): placement refs, CPU/RAM/NUMA/firmware/TPM, boot order, disks and NICs; exported/cloned/purged with tenant. |
| `skywriter_vm_pools.json` | Tenant VM capacity pools (`SkywriterVmPoolDTO`): site, max VMs, vCPU/memory limits and status; exported/cloned/purged. |
| `skywriter_vms.json` | Tenant virtual-machine shells (`SkywriterVirtualMachineDTO`): desired/observed lifecycle states/generations, validated config snapshot, disks/NICs/attached volume IDs, provider status/observed facts, #104 anti-affinity tags, migration state/mode/source/target/progress/timestamps, observed placement and optional CMDB `ciId`; exported/cloned (template/pool/spec/source IDs and volume links remapped), purged. |
| `skywriter_templates.json` | Tenant VM templates (`SkywriterTemplateDTO`): validated config snapshot, site/source VM/spec links, status/provider fields; exported/cloned with VM/spec links remapped, purged. |
| `skywriter_isos.json` | Tenant ISO media metadata (`SkywriterIsoDTO`): version, non-secret HTTP(S) source URL, checksum, size, active flag; exported/cloned, purged. |
| `skywriter_console_sessions.json` | Tenant console session broker/audit records (`SkywriterConsoleSessionDTO`): VM/site links, VNC/SPICE protocol, gateway URL, SHA-256 token hash only (raw one-time token never stored), status/expiry/start/end/origin metadata; operational-only, excluded from tenant exports/clones and purged on deletion. |
| `skywriter_leases.json` | Tenant-scoped operation lease/epoch fence records (`SkywriterLeaseDTO`): operation/site links, monotonic epoch, acquiring control-plane `leaderEpoch`/`fencingToken`, holder, SHA-256 token hash only (raw one-time token returned once on acquire), desired generation/snapshot hash, active/expired/released status, expiry/release timestamps; operational-only, excluded from tenant exports/clones and purged on deletion. |
| `skywriter_usage_records.json` | Bounded tenant usage dedupe/audit window (`SkywriterUsageRecordDTO`): requested project/site/resource type/id, metric, non-negative quantity, validated unit/period/source, record idempotency key, server-derived billable candidate, bounded sanitized metadata and ingestion timestamp; oldest records pruned at `usageLimits.maxStoredRecords` (default 1,000); no secrets/raw logs; not exported/cloned, purged on tenant deletion. |
| `skywriter_usage_rollups.json` | Bounded tenant usage summary totals (`SkywriterUsageRollupDTO`) grouped by project/site/resource type/id/metric/unit/period with quantity, record count, sources, billable candidate, last ingest timestamp, cap `usageLimits.maxRollups` (default 2,000); full export/clone includes tenant-scoped rollups with resource/project references remapped and `lastIngestedAt` cleared; purged on tenant deletion. |
| `skywriter_secret_refs.json` | Tenant-scoped metadata-only Skywriter secret references (`SkywriterSecretRefDTO`): provider (`openbao`/`vault`/`docker_secret`/`kubernetes_secret`/`dev_file`), purpose, scope (`platform`/`site`/`host`/`tenant`), non-secret `path`/`key`/optional `version`, optional site/host links, rotation/expiry/resolution timestamps, bounded non-secret `metadata` and audit actor/timestamps; never secret values (`hasValue=false`/`valueStored=false`), responses report `resolutionStatus`. Platform/site/host scopes require platform secret-admin authority; full export/clone includes only tenant-scoped refs as locator metadata with resolution timestamps cleared and excludes platform/site/host refs; cascade-deleted with tenant. |
| `app_provider_endpoints.json` | Per-tenant remote app/provider endpoint config: base URL, explicit host allowlist, HTTPS/TLS/SSRF/private-host flags, timeout/response-size/retry bounds, active flag and AES-256-GCM encrypted write-only credentials; sanitized summaries only, excluded from exports/clones/backups and purged on deletion. |
| `federation_peers.json` | Per-tenant connected-installation peer registry: install id/name/base URL/remote tenant ids, calling/provider apps, provider API version, allowed scopes, auth mode/direction, credential reference, active state, bounded last health/last call metadata and AES-256-GCM encrypted outbound credentials; sanitized summaries only, excluded from exports/clones/backups and purged on deletion (rewritten by app-secret rotation). |
| `standalone_auth_codes.json` | Per-tenant standalone OIDC/PKCE one-time app authorization codes: SHA-256 hash, user/app/provider/redirect/PKCE challenge/scope subset, created/expiry/used timestamps; bounded, operational-only, excluded from exports/clones/backups and purged on deletion. |
| `standalone_auth_refresh.json` | Per-tenant rotating standalone refresh tokens: SHA-256 hash, user/app/provider/granted scopes, expiry/revocation/rotated reason timestamps; bounded, operational-only, excluded from exports/clones/backups and purged on deletion. |
| `identity_federation_replay.json` | Per-tenant identity federation assertion replay protection: SHA-256 key hash (jti + assertion hash), trusted provider id, used/expiry timestamps; bounded, operational-only, excluded from exports/clones/backups and purged on deletion. |
| `federation_external_references.json` | Per-tenant generic cross-install references: local owner type/id, remote install/tenant ids, opaque remote object type/id, optional URL/label and bounded secret-free/PEM-rejecting cached projection metadata, source/linked actor/idempotency key, verification/refresh timestamps/error; full export/clone includes references with local owner IDs remapped; purged on tenant deletion. |
| `provider_idempotency.json` | Bounded per-tenant gateway idempotency receipts for mutating provider operations (calling app/provider/operation/idempotency key/request hash/result/status/timestamp); operational-only, excluded from exports/clones/backups, purged on tenant deletion. |
| `webhook_subscriptions.json` | Tenant outbound webhook subscriptions: name, URL, AES-256-GCM encrypted write-only signing secret, selected event types (`*` or catalog IDs), active flag, allow-listed `X-*` headers and last-delivery summary. Secrets are never returned or exported. |
| `webhook_events.json` | Tenant canonical domain event outbox (`tiny-tickets.event.v1`): event id/type/version, privacy level, actor, entity id/reference, safe payload snapshot, correlation/idempotency keys and timestamps; operational history, not exported. |
| `webhook_deliveries.json` | Webhook delivery log: subscription/event links, target URL, status (`queued`/`delivered`/`retrying`/`dead_letter`), attempts, generation, last HTTP status/error and timestamps; operational history, not exported. |
| `knowledge.json` | KCS knowledge articles: title, summary, body, category, `audience` (`internal` agents-only default or `end_user` for Work Plaza Help), tags, linked CIs, `ownerId`, `reviewIntervalDays`, `reviewDueAt`, `lastReviewedAt`, lifecycle state and events. |
| `knowledge_feedback.json` | Tenant knowledge helpfulness votes: article id, source (`staff`/`requester`/`public_token`), helpful boolean, optional comment, submitter id/name/role or hashed public token, created timestamp; deduped per user or token. |
| `knowledge_versions.json` | Immutable knowledge article snapshots: article id, version number, title/summary/body/category/audience/asset tags/owner/review settings/status, source (`created`/`update`/`published`/`restored`/`migrated`), note, creator and timestamp. |
| `sla_levels.json` | Per-tenant SLA matrix by CI business criticality and environment (response/resolution minutes and availability target). |
| `sla_calendars.json` | Tenant SLA business calendars: name, IANA timezone, 24/7 flag, weekly working intervals, holiday dates, default/active flags and optional support-group/CI/contract assignments. |
| `sla_policies.json` | Tenant SLA policy: incident/request/change pause statuses, service-request response/fulfilment targets by priority, change implementation targets by type and near-breach threshold. |
| `sla_alerts.json` | Idempotent near-breach/breach escalation log keyed by entity, clock and threshold with due/remaining details and queued outbox message reference. |
| `tenant_categories.json` | Tenant custom categories per object type; immutable base categories come from `config/itsm/*.json`. |
| `customer_organisations.json` | Customer organisations: name/code/status, account manager, description, LDAP source/directory scope. |
| `customer_contacts.json` | Customer contacts: organisation, optional linked tenant user, name/email/phone/title/location, VIP, preferred contact, LDAP DN. |
| `customer_sites.json` | Customer sites: organisation, name, country/location/address, timezone, service hours. |
| `customer_contracts.json` | Customer contracts/entitlements: reference, status, term dates, support hours, availability, incident SLA overrides and covered CIs. |
| `views.json` | Saved shared/private cross-entity views: sections, filters, owner, icon, shared default flag. |
| `view_preferences.json` | Per-user personal default view selection (tenant + user + view id). |
| `vulnerabilities.json` | Generic imported vulnerability definitions (CVE/identifier, severity/CVSS, affected CPE product/version ranges, references, source). |
| `archive/<year>/*.json` | Per-tenant archived closed/cancelled/completed records partitioned by terminal year (core ITSM records plus provider packages for Doc Drawer, Scope Crepe projects, Sale Sail, Work Plaza inventory, customers and contracts); excluded from normal active searches but resolvable by id and read-only when applicable. |
| `governance_lifecycle_*.json`, `governance_archive_holds.json` | Governance lifecycle policies/revision, bounded ledger, stage-2 index/tombstones, review queue, four-eyes approval requests/decisions and legal/retention holds; policies export with blueprints/clones while operational lifecycle state is purged on tenant deletion. |
| `governance_obligations.json` | Tenant obligation register overrides/custom entries: framework/regulator/recurrence/evidence owner, per-service applicability, configurable notification clocks and evidence acknowledgement status/notes/timestamp/actor; exported with blueprints/clones and purged on tenant deletion. |
| `attachments.json` | Attachment metadata: id, tenant, entity type/id, sanitised filename, MIME, extension, size, SHA-256, description, uploader and timestamp. Binary blobs live in the owning tenant's blob directory (`attachments/` by default or configured `blobPath`) with generated ids and deny-all `.htaccess` (never committed). |
| `tenant_value_lists.json` | Tenant custom option-list entries (locations, service hours, availability targets, vendors, operating systems, environments, service catalogue, Work Plaza catalogue categories with icon/colour/order); base entries come from `config/itsm/*.json`. |
| `tickets.json` | Incident aggregates including requester details and email preference, classification, assignment, linked `assetIds`, SLA state, comments and timeline events. |
| `routing_rules.json` | Ordered routing rules with match mode, conditions, target group and assignment strategy. |
| `outbox.json` | Queued, leased, sent and failed mail records with recipient, subject, rendered bodies, queue/message ids, lease state, attempts, transport and error. |
| `user_notifications.json` | Per-user in-app notification inbox entries: recipient `userId`, `appId`, stable `type`, safe `entityType`/`entityId`/`reference`/`params`, `actionHref`, actor, `createdAt`/`readAt` and optional `dedupeKey`; capped at 200 newest per user, excluded from tenant export/clone/backup as personal operational state and purged on tenant deletion. |
| `privacy_requests.json` | Tenant privacy/GDPR data-subject requests: reference, type, requester contact, status/verification/deadline metadata, requester-visible and internal audit events, erasure preview, prepared export metadata/bundle (temporary, expires) and intake rate-limit buckets. Export bundles are stripped on tenant export/clone. |
| `privacy_restrictions.json` | Tenant requester-email processing/email suppression restrictions applied through privacy requests and checked by outbound notification composition. |
| `counters.json` | Per-tenant sequence counters (stored inside each tenant directory) for incidents, CIs, changes, releases, problems, service requests and knowledge articles (`INC-000001`, `CI-000001`, `CHG-000001`, `REL-000001`, `PRB-000001`, `SR-000001`, `KB-000001`). |
| `rate_limits.json` | Hashed sign-in throttle buckets (keyed by hash of IP + email). |
| `mail_queues.json` | Tenant mail accounts (legacy filename): name, 1:1 mailbox/From email, enabled/default/outbound/inbound capability flags and timestamps. |
| `tenant_directories.json` | Per-tenant LDAP/AD connection config, auto-provisioning/organisation/group attributes and AD group -> role mappings; bind password encrypted with AES-256-GCM (not plaintext). |
| `mail_agents.json` | Last heartbeat metadata reported by mail agents (name, version, accounts, last error, last seen). |

`secrets.json` schema:

```json
{
  "version": 1,
  "app": {
    "initialized": true,
    "appSecret": "<64 hex characters>",
    "credentialHashSecretEncrypted": "v1:... (AES-256-GCM wrapped key for app-credential secret hashes; survives app-secret rotation)",
    "secretRotatedAt": "2026-01-01T00:00:00.000Z (optional)",
    "setupCompletedAt": "2026-01-01T00:00:00.000Z"
  },
  "users": [
    {
      "id": "usr_...",
      "tenantId": "ten_...",
      "name": "Alex Morgan",
      "email": "alex@example.org",
      "title": "",
      "passwordHash": "<password_hash() digest or empty for LDAP users>",
      "roles": ["core:master_administrator"],
      "assignments": [
        {"role": "core:master_administrator", "scopeType": "tenant", "scopeId": null}
      ],
      "groupIds": ["grp_..."],
      "authSource": "local",
      "externalId": null,
      "directoryId": null,
      "accountType": "person",
      "apiOnly": false,
      "active": true,
      "createdAt": "...",
      "updatedAt": "...",
      "lastLoginAt": null,
      "apiTokens": [
        {"id": "tok_...", "name": "mail-agent-1", "type": "mail_gateway",
         "abilities": ["core:mail.agent"], "tokenHash": "<sha256>", "createdAt": "...", "lastUsedAt": null}
      ]
    }
  ]
}
```

The file holds password hashes (not plaintext passwords), scoped role assignments, support-group memberships, hashed API tokens, optional LDAP linkage, plus the application secret used to sign unsubscribe tokens and encrypt directory bind passwords. It lives outside `public/` and is never served by the web server. `data/.htaccess` additionally denies all access if a host is misconfigured. Plaintext passwords and plaintext API tokens are never stored, and the API never returns `passwordHash` or token hashes.

## Storage capabilities and migration

The active tenant storage volume advertises explicit limits through `StorageCapabilitiesDTO` (`GET /api/health` -> `data.storage` and `/api/auth/context` -> `storage`): driver, tenant-scoped tree, archive partitions, transactions, multi-writer safety, full-text history search and materialized read models. JSON is the dependency-free default per-tenant volume for small/demo/test deployments; SQL/PDO (per-tenant SQLite file, dedicated per-tenant PostgreSQL database) is implemented behind the same repository contracts. Repository contract scenarios live in `tests/storage_contract.php` and run against JSON, SQLite (when `pdo_sqlite` is loaded) and PostgreSQL when `TINY_TICKETS_TEST_POSTGRES_DSN` is set. See [`docs/storage.md`](storage.md) for the tenant volume layout, blob storage, backup/restore, capability boundary and scoped search contract.
