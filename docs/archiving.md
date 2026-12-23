# Records and data lifecycle (Governance)

## Strategy

Tiny Tickets keeps production data lean through the built-in **Governance** app (`/governance`, `/api/governance/lifecycle`). Lifecycle is staged so production restore is always deliberate:

```text
production records / Doc Drawer / Scope Crepe / Sale Sail / Work Plaza / customers & contracts
        |  eligibility age (default 90 days, ~3 months)
        v
stage 1 - near-line archive (provider-owned entries under the tenant tree)
        |  stage1Next: stage2 | expire | retain | review | anonymize
        v
stage 2 - long-term cold archive (ArchiveStorageProviderInterface)
        |  stage2Next: retain | expire | review | anonymize
        |  restore to stage 1 first; production restore remains separate
        v
retention, expiry (purge / tombstone / anonymize) or review
```

Archive providers implement `ArchiveObjectProviderInterface` (`src/Contracts/ArchiveObjectProviderInterface.php`) and register in `ArchiveObjectProviderRegistry` in `src/App.php`. The core lifecycle engine does not hard-code object types: providers declare `objectTypes()`, own active counts and stage-1 package reads/writes/restoration, build/re-store stage-2 packages, and expose payload/package anonymisation and active privacy payloads. Shipped providers are `TinyTicketsRecordsArchiveProvider` (`tiny_tickets`), `TinyTicketsCustomerArchiveProvider` (`tiny_tickets_customers`), `DocDrawerArchiveProvider` (`doc_drawer`), `ScopeCrepeArchiveProvider` (`scope_crepe`), `SaleSailArchiveProvider` (`sale_sail`) and `WorkPlazaArchiveProvider` (`work_plaza`). Generic stage-1 aggregate packages use `Stage1PackageStore` and `archive/<year>/<objectType>.json`; existing core-record and Doc Drawer package formats remain unchanged.

```text
data/tenants/<tenantId>/
  governance_lifecycle_policies.json    # tenant retention policy overrides + revision
  governance_lifecycle_ledger.json      # bounded audit trail of previews/runs/restores/policy/hold changes
  governance_lifecycle_stage2.json      # stage-2 index entries + minimal tombstones
  governance_lifecycle_reviews.json     # review-required queue and resolutions
  governance_lifecycle_approvals.json   # four-eyes manual lifecycle approval requests/decisions
  governance_archive_holds.json         # legal/retention hold register
  tickets.json / changes.json / problems.json / service_requests.json   # active records
  drawer_drawers.json / drawer_nodes.json / drawer_revisions.json / drawer_files.json / ...
  customer_*.json / customer_contracts.json / projects.json / work_items.json / sprints.json / ...
  sale_sail_*.json / work_plaza_products.json
  archive/
    2024/
      tickets.json
      changes.json
      problems.json
      service_requests.json
      drawer_drawers.json               # sealed, checksummed stage-1 Doc Drawer packages
      projects.json                     # Scope Crepe aggregate packages
      customers.json / contracts.json   # Tiny Tickets customer/contract packages
      sale_sail_leads.json / sale_sail_opportunities.json / sale_sail_offers.json
      work_plaza_products.json
```

Stage 1 packages stay inside the platform-managed tenant boundary. Stage 2 uses a storage provider boundary: the dependency-free reference adapter `LocalColdArchiveProvider` writes checksummed packages to the tenant's cold archive directory inside its blob/storage area (`<tenant blob directory>/cold_archive` by default, or `blob.coldPath` when configured; `TINY_TICKETS_COLD_ARCHIVE_DIR` remains an optional provider root override). Remote/tape/object-storage adapters implement `ArchiveStorageProviderInterface` in external workers/providers; core never performs network I/O.

## Policies

Governance managers (`core:governance.manage`) configure policies in **Governance -> Data lifecycle** (`#/governance`) or `PATCH /api/governance/lifecycle/policies/{objectType}`; board members (`core:governance.view`) and tenant/master administrators can view overviews, holds, tombstones and ledger entries.

| Object type | Provider | Default eligibility age | What moves |
| --- | --- | --- | --- |
| `tickets` | `tiny_tickets` | 90 days | Closed/cancelled incidents (clock: `closedAt` -> `resolvedAt` -> `updatedAt`) into yearly `tickets.json` |
| `changes` | `tiny_tickets` | 90 days | Completed/failed/cancelled changes (clock: `actualEndAt` -> `cancelledAt` -> `updatedAt`) |
| `problems` | `tiny_tickets` | 90 days | Closed/cancelled problems |
| `service_requests` | `tiny_tickets` | 90 days | Fulfilled/rejected/cancelled service requests (also Work Plaza requests) |
| `drawers` | `doc_drawer` | 90 days | **Archived** Doc Drawer spaces: whole drawer aggregate (drawer metadata, nodes/folders/pages/files, revisions, comments, manifests and referenced content-addressed blobs) sealed into an integrity-checked near-line package |
| `customers` | `tiny_tickets_customers` | 90 days | Inactive customer organisations with their contacts, sites and contracts as one aggregate package |
| `contracts` | `tiny_tickets_customers` | 90 days | Expired or cancelled customer contracts |
| `projects` | `scope_crepe` | 90 days | **Archived** Scope Crepe projects: project aggregate with work items, sprints, standups, standup sessions, ceremony sessions, delivery history events/snapshots, project access ACL rows and PRINCE2 governance documents |
| `sale_sail_leads` | `sale_sail` | 90 days | Converted or disqualified Sale Sail leads |
| `sale_sail_opportunities` | `sale_sail` | 90 days | Won or lost Sale Sail opportunities |
| `sale_sail_offers` | `sale_sail` | 90 days | Accepted, declined or superseded Sale Sail offers |
| `work_plaza_products` | `work_plaza` | 90 days | Removed Work Plaza product/subscription inventory lines |

Each policy stores:

| Field | Default | Validation |
| --- | --- | --- |
| `enabled` | `true` | boolean |
| `ageDays` | 90 | whole days 1-3650 |
| `stage1RetainDays` | 365 | whole days 1-36500 |
| `stage1Next` | `stage2` | `stage2`, `expire`, `retain`, `review`, `anonymize` |
| `stage2RetainDays` | 1825 (~5 years) | whole days 1-36500 |
| `stage2Next` | `retain` | `retain`, `expire`, `review`, `anonymize` |
| `expireMode` | `purge` | `purge`, `tombstone`, `anonymize` |

Defaults and the controlled action/mode vocabularies live in `config/itsm/governance.json` (`governance.lifecycle`), are server-validated on policy updates/import, and are exposed through `/api/auth/context` metadata for forms. Policy updates increment a tenant `revision` and are recorded in the ledger. Stage-2 entries snapshot the policy that moved them (including revision, stage-2 retention, next action and expiry mode); later policy changes do not retroactively shorten or extend existing stage-2 entries. Policies are exported in tenant blueprints/clones; the operational ledger, stage-2 index, tombstones, review queue, approvals and holds are not exported. All governance files are purged by cascade tenant deletion. Existing policies (including legacy five-object policies and the new provider object types/actions) are normalised offline with `php bin/migrate-governance-lifecycle`.

## Running

- **Governance UI:** **Preview archive** (dry run) shows eligible counts and stage outcomes, **Run archive now** applies enabled policies and records the result in the lifecycle ledger. Cross-app near-line stage-1 entries and Doc Drawer packages can be restored from the Governance page; stage-2 packages have **Restore to stage 1**; pending destruction/review items, review-required entries and four-eyes approval requests each have dedicated workflow sections. Legal holds can be created and released with reasons, or requested through the four-eyes approval workflow.
- **API:** `GET /api/governance/lifecycle`, `PATCH /api/governance/lifecycle/policies/{objectType}`, `POST /api/governance/lifecycle/run` (`{dryRun, objectTypes?}`), `POST /api/governance/lifecycle/drawers/{id}/restore`, `POST /api/governance/lifecycle/stage1/{objectType}/{id}/restore` (`{dryRun?}`), `POST /api/governance/lifecycle/stage2/{id}/restore` (`{dryRun?}`), `GET/POST /api/governance/lifecycle/approvals`, `POST /api/governance/lifecycle/approvals/{id}/decision` (`{decision: approve|reject, note}`), `POST /api/governance/lifecycle/holds`, `POST /api/governance/lifecycle/holds/{id}/release` (`{reason}`).
- **Durable worker:** enqueue job type `data_lifecycle` (payload `{dryRun?, objectTypes?}`, tenant-scoped or global) and process it through the existing leased CLI worker (`bin/job-worker --once --type=data_lifecycle`). The same sweep performs stage-1 moves, stage-2 cold storage moves and retention-snapshot expiry. The existing `archive_records` job remains available for legacy core-record-only sweeps.
- **Legacy CLI:** `php bin/archive-records [--days=90] [--tenant=<slug|id>] [--dry-run]` continues to archive the four core record types directly (all tenants or one tenant runtime).
- **Offline migration:** `php bin/migrate-governance-lifecycle [--data-dir=DIR] [--sqlite=FILE] [--dry-run]` normalises existing policy documents to include all provider object types, stage settings/revision and the review/anonymize actions/modes, adds `tombstones` to existing stage-2 documents and normalises hold documents. It is idempotent.

## Stage 2 long-term storage

- **Move:** when a stage-1 package reaches `stage1RetainDays` and `stage1Next = stage2`, the sweep seals the package with the configured provider, verifies the provider checksum/receipt, and only then removes the stage-1 source and writes a stage-2 index entry. If sealing or verification fails, the stage-1 source remains intact and an error is reported in the run summary/ledger.
- **Restore:** stage 2 requires retrieval **to stage 1 first** (`restoreStage2`). Retrieval verifies the provider envelope/checksum and that the package tenant/type/object identity matches the index entry. The package is reinserted into stage 1, the provider must confirm destruction of the cold package, and the stage-2 entry is removed. Doc Drawers then still need the separate stage-1-to-production restore and unarchive action; corrupted/tampered/mismatched packages return `409 archive_stage2_integrity_failed` without changing the entry.
- **Expiry / review / anonymisation:** entries advance after their snapshotted stage-2 retention when `stage2Next` is `expire`, `review` or `anonymize` and the object type policy remains enabled. `expire` honours the snapshotted `expireMode`: `purge` destroys the provider package and removes the index entry; `tombstone` destroys the payload and keeps a minimal audit tombstone (`governance_lifecycle_stage2.json` `tombstones`, surfaced in the Governance overview); `anonymize` re-seals the package with personal data replaced, verifies the provider receipt and keeps the anonymised entry. `review` queues the entry for governance review. Provider destruction must be confirmed before the index entry is removed. Expiry and stage moves skip packages matched by legal holds or embedded `legalHold` flags. The stage-2 overview/API decorates every entry with `destructionStatus` (`retained`, `scheduled_destruction`, `pending_destruction`, `blocked`, `pending_approval`, `scheduled_review`, `review_pending`, `scheduled_anonymisation`, `anonymisation_pending`, `anonymised`) and `pendingDestruction`, so blocked or approval-pending packages surface in a dedicated pending-destruction workflow and cannot be mistaken for ordinary retained records.

## Policy review, anonymisation and four-eyes approvals

- **Review action:** when `stage1Next` or `stage2Next` is `review`, eligible entries are flagged idempotently in `governance_lifecycle_reviews.json` with `review_required` ledger events instead of being moved/expired. Restoring, moving to stage 2, expiring or anonymising resolves the pending review with a recorded resolution. The Governance page lists pending and resolved reviews separately.
- **Automatic anonymisation:** `stage1Next=anonymize`, `stage2Next=anonymize` or the `expire` action with `expireMode=anonymize` invokes the provider's payload/package anonymiser. Stage-1 entries are rewritten with `anonymisedAt`; stage-2 packages are re-sealed and verified and the index checksum/size updated. Anonymised entries remain retained and are skipped by future moves/expiry. Providers retain domain-specific redaction (for example Doc Drawer revision hashes, customer codes, Work Plaza user identity fields) and scrub free-text email addresses.
- **Four-eyes manual approvals:** manual early expiry, early anonymisation and hold release/override go through `governance_lifecycle_approvals.json` (`POST /api/governance/lifecycle/approvals`). Requests require `core:governance.manage`, a target archive entry or hold, an allowed action and a reason. Duplicate matching pending requests return `409 archive_approval_already_pending`. A decision requires `core:governance.approve` or `core:governance.manage`; the requester can never approve their own request (`409 archive_approval_self_approval`), rejection requires a note, and approved requests execute the action atomically and record actor/requester/reason/override details in the ledger. Early expiry/anonymisation against a held entry requires an explicit `overrideHold` flag and reason (`409 archive_hold_override_required` otherwise); `hold_release` releases the named hold after four-eyes approval. The Governance page shows pending/approved/rejected requests with approve/reject forms and disables self-approval with an awaiting-another-approver indicator.

## Legal and retention holds

`ArchiveHoldService` stores active/released holds in tenant `governance_archive_holds.json`. A hold can target one object type or `all`, optionally one record id and/or a data subject email/name, with a mandatory reason/reference. Constraints combine: empty constraints are wildcards and all non-empty constraints must match. Active holds are visible in Governance; release requires a reason, is recorded in the lifecycle ledger and cannot be repeated (`409 archive_hold_already_released`).

Holds block stage-1-to-stage-2 moves, stage-1/stage-2 expiry/anonymisation and privacy erasure for matching archive packages across every stage. Embedded ticket `legalHold` flags are honoured alongside the central register. Manual early expiry/anonymisation against a hold requires a four-eyes approval request with `overrideHold: true` and a reason. Direct release remains available to `core:governance.manage` with a reason and is recorded in the ledger; hold release can also be requested through the four-eyes approval workflow. Privacy erasure may proceed only through the existing explicit legal-hold override with approval reason and the tenant privacy policy permitting overrides.

## Cross-stage privacy (GDPR)

`DataLifecycleService` exposes archive traversal hooks registered as the `archive_stages` `PrivacySubjectProviderInterface` in the Governance privacy centre (`PrivacyRequestService`):

- **DSAR/access and portability export:** subject export bundles include matching stage-1 records, stage-2 record packages, stage-1 drawer packages and stage-2 drawer packages under `sections.archive` with summary counts alongside active-app provider sections; active and archive legal holds are reported once in erasure previews (deduplicated across providers).
- **Erasure/anonymisation:** erases/redacts matching personal data in stage-1 provider packages/partitions, stage-1 drawer packages (recomputing package checksums) and stage-2 provider packages (re-sealing and verifying provider checksums, updating stage-2 index checksums), and scrubs matching names/emails from archive entry labels. Matching archive holds/legal holds block execution unless explicitly overridden.
- **Rectification:** applies corrected name/email/phone/jobTitle/location values to structured requester fields, string content and archive entry labels across active records, stage-1 partitions/drawer packages and stage-2 packages, re-sealing stage-2 checksums.
- **Restriction/lift:** propagates `processingRestricted` flags and counts through stage-1 and stage-2 record/drawer payloads while the tenant-wide restricted-email register suppresses outbound email.

## Doc Drawer archival workflow

1. A drawer manager archives a drawer (`POST /api/drawer/drawers/{id}/archive` or the **Archive drawer** action) - it becomes read-only. Folders, pages and files can be archived/restored individually (`POST /api/drawer/nodes/{id}/archive|restore`); archived nodes are hidden from the active tree and listed under **Archived items** for restore.
2. After the drawer has been archived for the `drawers` policy age, the lifecycle sweep seals the complete drawer aggregate into `archive/<year>/drawer_drawers.json` with a SHA-256 checksum and blob hashes. Active drawer/node/revision/file/comment/manifest documents and unreferenced blobs are removed only after the archive package is written and checksum-verified.
3. Doc Drawer home lists near-line packages for drawer managers/governance roles (`storageStage: stage1`). **Restore from near-line** verifies checksum and blob hashes, restores the drawer aggregate and blobs into production in its archived read-only state, and records a ledger entry. Corrupt/tampered packages return `409 drawer_archive_integrity_failed` without partial restoration; an active id/key collision returns `409 drawer_archive_conflict`.
4. The drawer can then be restored from Doc Drawer (`POST /api/drawer/drawers/{id}/restore`) to become editable again. Restored siblings do not overwrite active data.

## Behaviour after core record archiving

- **Active lists/searches exclude archived records by default**, keeping current views fast and uncluttered.
- **Incidents page** has an **Archived** selector: `Hide archived` (default), `Include archived`, `Archived only` plus From/To date inputs. Archived rows carry an `Archived` badge. Exact ticket reference/id lookups resolve active and archived partitions automatically; term searches with archived scope require bounded From and To dates (bounded history opt-in; unbounded archive/history text search returns `422 validation_failed`).
- **Indexed archive search:** SQLite maintains `archive_fts` (FTS5) and `archive_records.reference`; PostgreSQL stores archive records in yearly `LIST (year)` partitions of `archive_records` with GIN `tsvector`, `reference`/`id` indexes and partition pruning for bounded archive queries. JSON archive files remain small-scale substring scans.
- **Detail pages still resolve archived records by id** (old links, bookmarks, linked items from reports/attachments continue to open). Ticket detail shows an `Archived - read-only` badge; stage-2 records are indexed until restored to stage 1.
- **Archived records are read-only:** update/comment/transition attempts return `409 record_archived`. Viewing, downloading attachments and following links still work.
- **Reporting** includes archived incidents when computing prior-year SLO trends; active backlog queries remain current-only.
- **Changes, problems and service requests** overviews show active records; archived details remain accessible by direct URL.
- **Attachments** attached to archived records remain listable/downloadable through the normal authorization checks.

## Notes for very large installations

The stage-1 archive remains dependency-free: active files stay small, while core record lookups check active files first and fall back to yearly archive partitions. Stage 2 is behind `ArchiveStorageProviderInterface` so conforming remote/cold providers can be supplied without changing core lifecycle orchestration. For very large installations, SQLite FTS5 archive indexing and PostgreSQL yearly `archive_records` partitions/GIN search implement the same archive model with indexed exact lookups and bounded archive term search (see [`storage.md`](storage.md)). Further compliance assessment/playbook work is tracked in [backlog #42](https://github.com/wenzler/tiny-tickets/issues/42).
