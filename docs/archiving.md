# Archiving closed records

## Strategy

Tiny Tickets keeps the **active** JSON files lean by moving terminal records older than a retention window into yearly cold-storage files:

```text
data/
  tenants/
    <tenantId>/
      tickets.json              # active/current incidents only for this tenant
      changes.json
      problems.json
      service_requests.json
      archive/
        2024/
          tickets.json
          changes.json
          problems.json
          service_requests.json
        2025/
          ...
```

This mirrors how larger ITSM systems (including BMC Helix-style deployments) partition closed history by year instead of scanning the entire historical table for day-to-day work.

### What moves

| Active file | Terminal statuses | Date used to decide age/year |
| --- | --- | --- |
| `tickets.json` | `closed`, `cancelled` | `closedAt` → `resolvedAt` → `updatedAt` |
| `changes.json` | `completed`, `failed`, `cancelled` | `actualEndAt` → `cancelledAt` → `updatedAt` |
| `problems.json` | `closed`, `cancelled` | `closedAt` → `cancelledAt` → `updatedAt` |
| `service_requests.json` | `fulfilled`, `rejected`, `cancelled` | `fulfilledAt` → `cancelledAt` → `updatedAt` |

The year directory is derived from that timestamp. Each archived item is stamped with `archivedAt`.

## Running it

```sh
# Preview
php bin/archive-records --dry-run --days=90

# Move records closed/fulfilled/cancelled more than 90 days ago
php bin/archive-records --days=90
```

Run it from cron/systemd timer (for example nightly) on writable installations. It is a no-op in read-only demo mode (`TINY_TICKETS_READ_ONLY=1`).

Archive files moved from the generation-1 flat layout (`data/archive/<year>/...`) to per-tenant trees via `php bin/migrate-json-layout` — see [`storage.md`](storage.md).

## Behaviour after archiving

- **Active lists/searches exclude archived records by default**, keeping current views fast and uncluttered.
- **Incidents page** has an **Archived** selector: `Hide archived` (default), `Include archived`, `Archived only`. Archived rows carry an `Archived` badge.
- **Detail pages still resolve archived records by id** (old links, bookmarks, linked items from reports/attachments continue to open). Ticket detail shows an `Archived · read-only` badge.
- **Archived records are read-only:** update/comment/transition attempts return `409 record_archived`. Viewing, downloading attachments and following links still work.
- **Reporting** includes archived incidents when computing prior-year SLO trends; active backlog queries remain current-only.
- **Changes, problems and service requests** overviews show active records; archived details remain accessible by direct URL.
- **Attachments** attached to archived records remain listable/downloadable through the normal authorization checks.

## Notes for very large installations

The archive is intentionally simple and dependency-free: active files stay small, while `find()` checks the tenant's active file first and falls back to its yearly archive files. For very large installations, move the same model behind a database/search implementation of the repository contracts with partitioned historical tables and archive-aware indexes (see [`storage.md`](storage.md)). The service/controller layer does not need to change.
