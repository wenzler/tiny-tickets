# Retention and anonymisation CLI

`DataLifecycleService` and Governance provide tenant-configurable lifecycle policies, stage-1/stage-2 archival, legal holds and privacy request erasure for archived/object pipelines. `bin/retention` is the focused operator CLI for age-based cleanup of terminal records and supporting data while preserving active records, legal holds, archives and audit expectations.

## Usage

```sh
php bin/retention [--tenant=<slug|id>] [--days=N] [--mode=anonymize|delete] [--types=tickets,outbox,...] [--dry-run] [--json]
```

- Default mode is `anonymize`; `--mode=delete` performs hard deletion from active files.
- Default ages per object type live in `config/itsm/retention.json` (`objectAgesDays`; `--days=N` overrides all selected types).
- `--dry-run` computes candidates/holds without writing any changes (works on read-only stores).
- Read-only deployments reject non-dry-run retention cleanly.
- Tenant selection scopes one tenant by id/slug; otherwise all initialized tenants are processed. Each run appends a bounded summary to tenant `retention_runs.json` (operational log, excluded from exports, removed by cascade deletion).

## Object types and safety rules

| Type | Eligible records | Anonymise behavior | Delete behavior |
| --- | --- | --- | --- |
| `tickets`, `changes`, `problems`, `service_requests` | terminal statuses (`closed`/`cancelled`/`completed`/`failed`/`fulfilled`/`rejected`) with terminal/updated date older than cutoff; archived-flag records skipped | requester contact/PII fields and narrative fields/embedded comments/events redacted; `anonymisedAt` set | record removed and linked attachments purged |
| `outbox` | `sent`/`failed` messages older than cutoff | recipient/name/subject/bodies/error scrubbed | row removed |
| `feedback` | `submitted`/`expired` rows older than cutoff | comment cleared, contact consent cleared | row removed |
| `comments` | embedded comments on tickets/changes/problems/requests older than cutoff | author/body anonymised | comments removed from parent records |
| `pirs`, `improvement_actions` | published/closed/cancelled PIRs and done/cancelled actions older than cutoff | titles/narrative fields redacted | row removed |
| `attachments` | uploads older than cutoff | binary content cannot be sanitised safely, so metadata + blob are removed and audited as `retention_deleted` | metadata + blob removed and audited |

Active records (non-terminal statuses), recent records, archived records (`archived: true`), and any record matching an active legal hold (via `ArchiveHoldService::blocksPayload` — object type/id, subject email/name, or `all` wildcard) are never modified; summary counts include `skippedHolds`. Archive packages/cold storage and tenant deletion remain governed by `DataLifecycleService`, `bin/archive-records` and `TenantDeletionService`.

## Tests and operations

PHP tests cover scanner pass/infected/timeout/fail-open behavior, attachment audit upload/download/delete/orphan cleanup, dry-run/idempotency, legal-hold exclusion, anonymisation and deletion of old records vs active preservation, read-only behavior, retry-safe tenant files and CLI help. Run `bin/retention --dry-run --json` before applying a new retention window and review `skippedHolds`/per-type counts.
