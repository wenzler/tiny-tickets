# Tenant-isolated storage, blobs, backup and restore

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

`TenantStorageRouter`, `SqlCollectionCatalog`, `PostgresSchema`, `JsonLayoutMigrationService` and `TenantDeletionService` derive app file/prefix/archive-type routing, SQL collection specs, layout-migration files and deletion file lists from registered `AppRuntimeProviderInterface` providers (`src/Apps/*AppProvider.php`) instead of kernel per-app lists. Each provider declares its persistent documents once through `documents()` / `AppDocumentDefinition` (tenant JSON file, app or core namespace, optional SQL table/columns/high-volume flag, archive type, deletion and migration inclusion); `AbstractAppRuntimeProvider` derives the legacy metadata accessors from those descriptors and `AppRuntimeRegistry::validate()` rejects duplicate document ownership, invalid descriptors, missing manifest providers and archive/descriptor drift at startup. `app_provider_endpoints.json` stores encrypted per-tenant remote provider endpoints and is excluded from exports/clones/backups while being purged on tenant deletion and rewritten by app-secret rotation. `TenantStorageRouter` also exposes app-aware operations (`readTenantApp`/`mutateTenantApp`/`tenantAppFileExists`, `tenantAppDirectory`, `tenantBlobDirectory($tenantId, $appId)`, `appStorageSummary`) and `AppContextService` builds `TenantContextDTO`/`AppContextDTO` from the tenant record, app manifest and effective grants. `events.json` and `event_inbox.json` are app-owned namespace documents. App modules declare their storage namespace/migrations, provider/consumer scopes, events and frontend/API mount metadata in `config/plugins.json` and implement `AppModuleInterface` through `AppModuleContractTrait`; cross-app calls use provider contracts with local/remote adapters and tenant-scoped app event outbox/inbox (`AppEventService`), with consumer inboxes stored in the consumer app namespace and domain mutations emitting declared events. The platform control plane is behind `PlatformControlClientInterface` (local JSON is the single-node bootstrap implementation; an HA control service can replace it later).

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

## Backup, restore and upgrades (no backend migration)

**Backup/restore into a fresh tenant volume is the only supported upgrade or backend-change path.** There is no live/offline database schema migration or backend-to-backend storage migration script.

- **Backup:** `POST /api/control/tenants/{id}/backup` (or `POST /api/tenants/{id}/backup` for the tenant's own administrator) returns a portable `tiny-tickets-tenant-backup` v1 package: `{format, version, createdAt, tenant:{name,slug}, bundle, checksum}`. The bundle is the full tenant export (`TenantTransferService` full mode with attachments and Doc Drawer blobs) and the package checksum is SHA-256 over the canonical bundle JSON. CLI: `php bin/tenant-backup --tenant=SLUG --output=FILE [--data-dir=DIR]`.
- **Restore:** `POST /api/control/tenants/restore` (platform administrator) accepts `{package, options}` where options may include `slug`, `name`, `storage` (driver/config) and `admin` (initial local tenant administrator handover). It verifies format/version/checksum, validates the bundle, creates a **fresh tenant** (optionally configuring its storage profile first), imports all sections with ID/reference remapping, and rolls back the new tenant on failure. CLI: `php bin/tenant-restore --file=FILE [--slug=SLUG] [--name=NAME] [--storage-driver=json|sqlite|pgsql] [--storage-config=JSON] [--admin-email=EMAIL --admin-name=NAME] [--data-dir=DIR]` (admin password via `TINY_TICKETS_TENANT_ADMIN_PASSWORD`).
- **Clean install:** `php bin/install` creates the platform control plane, first tenant and master administrator; `--tenant-dump=FILE` injects a tenant export bundle into the first tenant and `--tenant-backup=FILE` accepts a portable backup package (checksum verified). Optional `--storage-driver`/`--storage-config` configure the first tenant storage profile/app bindings and `--tenant-admin-*` create the initial local tenant administrator handover; `bin/tenant-restore` (or the restore API) remains available to restore additional packages into fresh tenant volumes.
- **Delete:** `POST /api/control/tenants/{id}/delete` / `POST /api/tenants/{id}/delete` requires `confirmSlug` and purges the default tenant volume and every app binding (JSON/SQLite/PG), blobs, cold archives, tenant jobs and tenant users.
- **App-secret rotation:** `php bin/rotate-app-secret --new-secret=HEX64|--generate [--dry-run] [--data-dir=DIR]` re-encrypts storage profile configs and other encrypted tenant/control secrets to a new installation app secret, retains app-credential secret-hash compatibility, invalidates all old `ttapp_` tokens/HMAC links and rolls back on failure. Stop the app and back up `data/` first.

Backups exclude password hashes, API tokens, LDAP bind passwords, app secrets, outbox bodies and runtime jobs; imported local users need a new password set by an administrator. See [`tenant-transfer.md`](tenant-transfer.md) and [`install.md`](install.md).

## Data format migrations vs storage changes

Domain data-format changes still ship explicit offline `bin/migrate-*` scripts (for example `bin/migrate-access-grants`, `bin/migrate-drawer-grants`, `bin/migrate-project-grants`, `bin/migrate-knowledge-quality`, governance lifecycle/compliance, CI option lists, approval policy). Those scripts rewrite current-generation tenant documents; they are not storage-backend migrations. The old global storage migration tooling (`bin/migrate-storage`, `StorageMigrationService`) and global `TINY_TICKETS_STORAGE`/SQLite/PostgreSQL environment configuration have been removed.

## Acceptance matrix

The PHP suite covers the tenant isolation matrix: JSON/SQLite/PostgreSQL per-tenant volumes, mixed backend configuration, duplicate emails across tenants, domain/path/query/subdomain resolution, pre-auth branding, realm mismatch rejection, per-tenant blob and cold archive isolation, tenant-runtime job placement and scoped dispatch, app namespace/lifecycle preservation, backup checksum rejection, restore into a fresh volume with attachments, tenant deletion cleanup and read-only mode. PostgreSQL application tests run when `TINY_TICKETS_TEST_POSTGRES_DSN` and `pdo_pgsql` are configured; SQLite tests run when `pdo_sqlite` is loaded.
