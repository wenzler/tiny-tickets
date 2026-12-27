# Tenant export, import and clone

Platform administrators and tenant administrators (for their assigned tenants) can move tenant layouts between installations or clone a configured workspace as an integrity-checked JSON bundle. The UI is on **Tenants** (`#/admin/tenants`): export buttons per row (blueprint/full for platform/master or granted tenant admin; blueprint for own tenant admin), **Import** per row for platform administrators, and **Clone from bundle** in the header. API routes: `GET /api/tenants/{id}/export`, `POST /api/tenants/{id}/import`, `POST /api/tenants/clone`.

## Bundle format (schemaVersion 1)

```json
{
  "format": "tiny-tickets-tenant",
  "schemaVersion": 1,
  "exportedAt": "2026-12-17T10:00:00.000Z",
  "mode": "blueprint",
  "source": {"tenantId": "ten_...", "name": "Contoso", "slug": "contoso"},
  "warnings": [],
  "counts": {"users": 2, "groups": 1, "...": 0},
  "sections": {
    "tenant": {"name": "...", "slug": "...", "supportEmail": "...", "timezone": "UTC", "brandColor": "#4f8cff"},
    "users": [], "groups": [], "routingRules": [], "assets": [], "categories": [],
    "valueLists": [], "slaLevels": [], "knowledge": [], "knowledgeVersions": [], "changeTemplates": [],
    "calendarWindows": [], "mailQueues": []
  },
  "integrity": {"algorithm": "sha256", "sectionsSha256": "..."}
}
```

- **`mode: "blueprint"`** contains tenant settings, users, support groups, routing rules, CIs, custom categories, tenant option lists, SLA matrix, knowledge articles plus their immutable `knowledgeVersions` snapshots, change templates, calendar windows and mail queues.
- **`mode: "full"`** adds `tickets`, `changes`, `problems`, `serviceRequests`, `feedback`, `knowledgeFeedback` (transactional helpfulness votes), `pirs`, `improvementActions`, `attachments` (metadata plus base64 content and SHA-256), `federationReferences` (cross-install external references: opaque remote ids are preserved and local owner IDs are remapped on clone/import) and per-tenant `counters`. Ticket `knowledgeArticleIds` are included with tickets and remapped to cloned/imported article ids.
- `integrity.sectionsSha256` is the SHA-256 of the canonical JSON encoding of `sections`. Import/clone verifies it and rejects modified or truncated files with `422 validation_failed`.
- Archived cold records and outbox email bodies are **not** exported; full export adds a warning saying so.

## Secrets and identity rules

Exports deliberately **never** include:

- `passwordHash`, `apiTokens`, `lastLoginAt` or directory ids for users;
- application secret, session data or API token hashes;
- LDAP bind passwords (directory credentials are not exported);
- outbox bodies or rate-limit data;
- webhook signing secrets, operational webhook event outbox and delivery log (safe subscription configuration is exported without secrets and cloned/imported subscriptions start inactive until a new signing secret is entered);
- encrypted app credentials/provider endpoints/connected-installation peers (`app_credentials.json`, `app_provider_endpoints.json`, `federation_peers.json`) — recreate credentials, remote endpoints and federation peers after import/clone; full exports include `federationReferences` (opaque remote ids, local owner ids remapped on clone/import), while gateway provider idempotency receipts (`provider_idempotency.json`) and standalone runtime auth material (`standalone_auth_codes.json`, `standalone_auth_refresh.json`) and identity-federation replay state (`identity_federation_replay.json`) are operational-only and excluded; `authConfig.identityFederation` exports without secrets and with federation/providers disabled, requiring secret re-entry after import/clone;
- scheduled report run history (`report_runs.json`); safe scheduled report subscription configuration (`report_subscriptions.json`) is exported and cloned/imported with scheduler/outbox delivery state reset and filter references remapped;
- OIDC client secrets and runtime authentication state (`auth_tokens.json`, `auth_sessions.json`, `auth_events.json`, `auth_mfa.json`, `auth_mfa_challenges.json`, `auth_oidc_states.json`). Sanitized `authConfig` (session/MFA policy and OIDC metadata) is exported with OIDC disabled; clone/import keeps OIDC disabled without a secret and warns administrators to re-enter it;
- personal operational notification inbox state (`user_notifications.json`) — like outbox bodies/runtime jobs it is not part of blueprint/full export, clone, import or backup, and stays local to each user's active tenant;
- SCIM provisioner API tokens (excluded like all API tokens); SCIM users/groups transfer through the normal user/group sections (group `externalId` preserved), and safe `tenantQuotas` overrides are exported/imported while runtime rate-limit counters stay operator state.

On import:

- A `master_administrator` role assignment is stripped from imported tenant users. If no tenant role remains, the user is imported as `service_requester`.
- New local users receive a random unguessable password hash (their old password hash is never exported). An administrator must set a new password before they can sign in; the result lists this warning.
- Users are matched by email **inside the target tenant**. When importing into an existing tenant where the email already belongs to that tenant, the account is updated in place (password hash, API tokens, ID and timestamps preserved). Duplicate emails in **other tenants** are allowed and do not block import; an email belonging to a global platform administrator is skipped with a warning and references to that user become `null` rather than crossing tenants.
- Option flags: `includeUsers` (default `true`) and `includeTransactions` (default `true`). Blueprint bundles never add transactions.

## Clone vs merge import

**Clone** (`POST /api/tenants/clone`) requires platform scope and creates a new tenant (`name`/`slug` optional; slug auto-derived if blank), then imports the bundle with all identifiers remapped. It is wrapped in a rollback: if any step fails, the new tenant and all partially written records/blobs are purged and the tenant row is deleted. `dryRun: true` validates and counts without writing.

**Merge import** (`POST /api/tenants/{id}/import`) requires platform scope and merges into an existing tenant:

- support groups match by `code`; CIs by `ciNumber`; users by email; SLA levels by `criticality + environment`; routing rules by name; change templates by name; calendar windows by `name + start`; categories by `objectType + id`; value lists by `listKey + id`; mail queues by email;
- knowledge articles and their versions, calendar windows/transactions always get new ids/references; knowledge version `articleId`/`ownerId`/`createdById`/asset references and feedback `articleId`/`submittedById` references are remapped (feedback is imported only from full transactional bundles); ticket `knowledgeArticleIds` reference remapped article ids; transaction records are imported as fresh copies (re-importing a full bundle duplicates transactions, while configuration stays idempotent);
- ticket/change/problem/service-request references use fresh per-tenant counters (`INC-...`, `CHG-...`, `PRB-...`, `SR-...`, `KB-...`); counters are merged with `max()` so future numbering never regresses;
- cross-references are remapped: group memberships, routing rule groups, CI owners/support groups/dependencies/DCIM parents, ticket/change/problem/request/feedback/PIR links, role-assignment queue/CI scopes, comment/event actor ids, attachment parent ids (`sale_sail_mail_message`, `sale_sail_offer`) and Sale Sail prospect/lead/opportunity/offer/activity ids, owner ids and offer approval actor ids (`submittedById`/`decidedById`) and links to Tiny Tickets customers/users (fresh `ssc`/`ssp`/`ssl`/`sso`/`ssf`/`ssa` ids), plus scheduled report filters (`serviceId`, `groupId`, `customerOrganisationId`, `contractId`), plus federation external-reference owner IDs (`incident`/`ticket`/`project`/`work_item`/`change`/`problem`/`service_request`) while remote install/object IDs remain opaque;
- attachments have their content SHA-256 checked before storage and receive new ids;
- `dryRun: true` returns counts and warnings without writing anything;
- custom value-list entries colliding with immutable base ids are skipped with a warning.

Tenant section export/import/clone handlers live in registered `AppRuntimeProviderInterface` providers (orchestrated by `TenantTransferService` through `AppTransferContext` id maps/phases): Tiny Tickets, Scope Crepe, Doc Drawer, Work Plaza, Sale Sail and Governance each own their blueprint/full/deferred sections, while kernel core handles identity, mail/admin settings, workflow primitives, attachments and access grants. Ordinary document collections use declarative `AppTransferSection` descriptors and `AppTransferSectionEngine`: sections declare phase, dependencies (validated and cycle-checked), export/prepare/save hooks, ID prefixes/maps, optional natural-key upsert lookups and secret stripping; the engine pre-plans IDs for dry-run/real parity, remaps references and counts imported rows. Work Plaza product inventory is migrated to this engine and default document-backed privacy/archive adapters (`DocumentPrivacyProvider`/`DocumentArchiveProvider`) cover ordinary collections while specialized providers remain for aggregates, blobs and cross-record matching. The bundle format and integrity checks are unchanged.

`GET /api/tenants/{id}/export?mode=blueprint|full&attachments=1` returns `{data: bundle}`. Full export skips missing or integrity-failed attachment blobs with warnings rather than exporting corrupt bytes. Full exports include transactional workspace data such as Work Plaza product inventory and Sale Sail CRM records (`saleSailCompanies`, `saleSailContacts`, `saleSailLeads`, `saleSailOpportunities`, `saleSailOffers`, `saleSailActivities`), which are omitted from blueprint exports and receive fresh remapped ids on import/clone; `includeTransactions=false` skips importing those transactional CRM records.

All transfer operations are authenticated, tenant-isolated and blocked in read-only deployments (mutations return `403 read_only`; export is read-only).

## Whole-tenant backup and restore (upgrade/backend-change path)

`TenantBackupService` wraps a full tenant export in a portable `tiny-tickets-tenant-backup` v1 package:

```json
{
  "format": "tiny-tickets-tenant-backup",
  "version": 1,
  "createdAt": "2026-12-23T10:00:00.000Z",
  "tenant": {"name": "Contoso", "slug": "contoso"},
  "bundle": {"format": "tiny-tickets-tenant", "schemaVersion": 1, "mode": "full", "sections": {}},
  "checksum": "sha256-of-canonical-bundle"
}
```

- **Backup:** `POST /api/control/tenants/{id}/backup` or `POST /api/tenants/{id}/backup` (platform administrator with tenant grant, compatibility master, or tenant administrator) returns the package; CLI `php bin/tenant-backup --tenant=SLUG --output=FILE [--data-dir=DIR]` writes it with mode `0600`. The full bundle includes tenant configuration, users (without password hashes/tokens), assets, transactions, attachments and Doc Drawer blobs; runtime jobs/outbox bodies and secrets are excluded.
- **Restore:** `POST /api/control/tenants/restore` (platform administrator) accepts `{package, options}`; CLI `php bin/tenant-restore --file=FILE [--slug=SLUG] [--name=NAME] [--storage-driver=json|sqlite|pgsql] [--storage-config=JSON] [--admin-email=EMAIL --admin-name=NAME] [--data-dir=DIR]` (admin password via `TINY_TICKETS_TENANT_ADMIN_PASSWORD`). Restore verifies format/version/checksum and bundle integrity, creates a **fresh tenant** (optionally configuring its storage profile and initial local tenant administrator), imports all sections with ID/reference remapping, and deletes the new tenant on failure. It never migrates an existing volume or backend.
- **Upgrade/backend switch:** take a backup, restore into a fresh tenant volume/install (optionally with a different storage driver), verify, then delete the old tenant. There is no live/offline storage migration tool.

## Restoring into a new installation

`php bin/install --tenant-dump=/path/to/export.json` restores a tenant export during first-run setup; `--tenant-backup=/path/to/backup.json` accepts a portable backup package (checksum verified) and applies the bundle's domains, logo, login message, brand colour and strict four-eyes setting. Optional `--storage-driver`/`--storage-config` configure the first tenant's storage profile and `--tenant-admin-*` create the initial tenant administrator handover. The script validates the bundle (format, schema version, mode and integrity checksum) before writing anything, creates the initial tenant/master administrator/first group/default mailbox, applies the bundle's tenant branding and strict four-eyes setting, and merge-imports the bundle into that first tenant. With a `full` bundle on an empty data directory this restores tenant configuration, users, assets, transactions, attachments and plugin data. Omitted tenant/group/mailbox setup parameters default to the bundle values so the setup group and mailbox merge instead of duplicating. Imported local users still receive unusable password hashes because exports never contain password hashes; the CLI master administrator is the break-glass login. See [`install.md`](install.md).
