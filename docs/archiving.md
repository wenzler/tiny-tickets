# Records and data lifecycle (Governance phase 1)

## Strategy

Tiny Tickets keeps production data lean through the built-in **Governance** app (`/governance`, `/api/governance/lifecycle`). Phase 1 implements the **near-line archive (stage 1)** for terminal ITSM records and whole Doc Drawer spaces:

```text
data/tenants/<tenantId>/
  governance_lifecycle_policies.json   # tenant retention policy overrides
  governance_lifecycle_ledger.json     # bounded audit trail of previews/runs/restores/policy changes
  tickets.json / changes.json / problems.json / service_requests.json   # active records
  drawer_drawers.json / drawer_nodes.json / drawer_revisions.json / drawer_files.json / ...
  archive/
    2024/
      tickets.json
      changes.json
      problems.json
      service_requests.json
      drawer_drawers.json               # sealed, checksummed stage-1 Doc Drawer packages
```

Stage 1 packages are still inside the platform-managed tenant boundary. Stage 2 (long-term external storage requiring restore to stage 1 before production restore) and automatic expiry/anonymisation are planned follow-up phases; phase 1 does not silently delete data.

## Policies

Governance managers (`core:governance.manage`) configure policies in **Governance → Data lifecycle** (`#/governance`) or `PATCH /api/governance/lifecycle/policies/{objectType}`; board members (`core:governance.view`) and tenant/master administrators can view overviews and ledger entries.

| Object type | Default eligibility age | What moves |
| --- | --- | --- |
| `tickets` | 90 days | Closed/cancelled incidents (clock: `closedAt` → `resolvedAt` → `updatedAt`) into yearly `tickets.json` |
| `changes` | 90 days | Completed/failed/cancelled changes (clock: `actualEndAt` → `cancelledAt` → `updatedAt`) |
| `problems` | 90 days | Closed/cancelled problems |
| `service_requests` | 90 days | Fulfilled/rejected/cancelled service requests |
| `drawers` | 90 days | **Archived** Doc Drawer spaces: whole drawer aggregate (drawer metadata, nodes/folders/pages/files, revisions, comments, manifests and referenced content-addressed blobs) sealed into an integrity-checked near-line package |

Policies can be disabled per object type and `ageDays` is validated between 1 and 3650 days. Defaults are **90 days (~3 months)**, never one day. Policies are exported in tenant blueprints/clones; the operational ledger is not exported. Both files are migrated with JSON layout changes and purged by cascade tenant deletion.

## Running

- **Governance UI:** **Preview archive** (dry run) shows eligible counts, **Run archive now** applies enabled policies and records the result in the lifecycle ledger. Near-line drawer packages can be restored from the Governance page or Doc Drawer home.
- **API:** `GET /api/governance/lifecycle`, `PATCH /api/governance/lifecycle/policies/{objectType}`, `POST /api/governance/lifecycle/run` (`{dryRun, objectTypes?}`), `POST /api/governance/lifecycle/drawers/{id}/restore`.
- **Durable worker:** enqueue job type `data_lifecycle` (payload `{dryRun?, objectTypes?}`, tenant-scoped or global) and process it through the existing leased CLI worker (`bin/job-worker --once --type=data_lifecycle`). The existing `archive_records` job remains available for legacy core-record-only sweeps.
- **Legacy CLI:** `php bin/archive-records [--days=90] [--dry-run]` continues to archive the four core record types directly.

## Doc Drawer archival workflow

1. A drawer manager archives a drawer (`POST /api/drawer/drawers/{id}/archive` or the **Archive drawer** action) — it becomes read-only. Folders, pages and files can be archived/restored individually (`POST /api/drawer/nodes/{id}/archive|restore`); archived nodes are hidden from the active tree and listed under **Archived items** for restore.
2. After the drawer has been archived for the `drawers` policy age, the lifecycle sweep seals the complete drawer aggregate into `archive/<year>/drawer_drawers.json` with a SHA-256 checksum and blob hashes. Active drawer/node/revision/file/comment/manifest documents and unreferenced blobs are removed only after the archive package is written and checksum-verified.
3. Doc Drawer home lists near-line packages for drawer managers/governance roles (`storageStage: stage1`). **Restore from near-line** verifies checksum and blob hashes, restores the drawer aggregate and blobs into production in its archived read-only state, and records a ledger entry. Corrupt/tampered packages return `409 drawer_archive_integrity_failed` without partial restoration; an active id/key collision returns `409 drawer_archive_conflict`.
4. The drawer can then be restored from Doc Drawer (`POST /api/drawer/drawers/{id}/restore`) to become editable again. Restored siblings do not overwrite active data.

## Behaviour after core record archiving

- **Active lists/searches exclude archived records by default**, keeping current views fast and uncluttered.
- **Incidents page** has an **Archived** selector: `Hide archived` (default), `Include archived`, `Archived only`. Archived rows carry an `Archived` badge.
- **Detail pages still resolve archived records by id** (old links, bookmarks, linked items from reports/attachments continue to open). Ticket detail shows an `Archived · read-only` badge.
- **Archived records are read-only:** update/comment/transition attempts return `409 record_archived`. Viewing, downloading attachments and following links still work.
- **Reporting** includes archived incidents when computing prior-year SLO trends; active backlog queries remain current-only.
- **Changes, problems and service requests** overviews show active records; archived details remain accessible by direct URL.
- **Attachments** attached to archived records remain listable/downloadable through the normal authorization checks.

## Notes for very large installations

The stage-1 archive remains dependency-free: active files stay small, while core record lookups check active files first and fall back to yearly archive partitions. For very large installations, move the same model behind partitioned historical tables/search indexes (see [`storage.md`](storage.md)). Stage-2 retrieval/restore and pending privacy erasure actions are tracked in [backlog #42](https://github.com/wenzler/tiny-tickets/issues/42).
