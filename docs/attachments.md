# Attachments

Tiny Tickets supports protected file attachments on all workspace records:

| Workspace entity | `entityType` | Upload capability |
| --- | --- | --- |
| Incidents | `ticket` | Agents (`tickets.update`) or requesters (`tickets.create`) who can access the incident |
| Changes | `change` | Change coordinators/managers (`changes.manage`) with access to the change |
| Problems | `problem` | Problem managers/coordinators (`problems.manage`) or creators (`problems.create`) with access |
| Service requests | `service_request` | Requesters who created/can view the request (`service_requests.create`) or managers (`service_requests.manage`) |
| Knowledge articles | `knowledge` | Knowledge authors/coordinators (`knowledge.create` / `knowledge.manage`) who can view the article |
| Configuration items | `asset` | Asset managers (`assets.manage`) or CI discovery update tokens (`ci.updateAny`) with CI access |
| Sale Sail mail messages | `sale_sail_mail_message` | Sale Sail users with `mail.use`/`manage` when editing a draft/change-requested message (owner or view-all manager); inbound agent attachments are stored via the trusted server path with the same validation rules; view follows Sale Sail view/mail permissions |

Attachments are available in the incident detail page, change detail page, problem detail page, service request dialog, knowledge article dialog, CI detail dialog and Sale Sail mail messages (including compose uploads and inbound MIME attachments).

## Security and manipulation protection

Attachments are treated as untrusted user-supplied binary data:

- **Private storage outside the web root.** Blobs live in `data/attachments/<random-id>.bin` under the configured data directory, with an auto-created deny-all `.htaccess`. Original filenames and extensions are never used as storage paths. Metadata lives in `data/attachments.json`.
- **No public URLs.** Every list, upload, download and delete call is an authenticated API request. Downloads are proxied through `GET /api/attachments/{id}/download`.
- **Tenant and entity access checks.** Every operation resolves the attachment by tenant and re-checks the parent record through that module's normal visibility logic (ticket/change/problem/service-request/knowledge/CI/Sale Sail mail message). Unrelated users, CI owners without change visibility, and other tenants receive `404`-style responses; upload/delete additionally require the appropriate write/manage capability.
- **CSRF/session policy.** Multipart uploads and deletes use the same session CSRF token requirement as all other mutating API calls. Bearer API tokens remain subject to the normal token permission/tenant rules.
- **Allow-listed file types verified from content.** Allowed: PDF, PNG/JPEG/GIF/WebP, plain text/log, CSV, JSON, DOCX/XLSX/PPTX and ZIP. The extension, detected MIME (`finfo`) and magic bytes must agree; images are checked with `getimagesizefromstring`; PDFs must start with `%PDF-`; JSON must parse; text files with binary/control bytes are rejected. Executable/active web formats (`.php`, `.html`, `.svg`, `.js`, etc.) are not allowed.
- **Size and count limits.** Configured in `config/itsm/attachments.json` (10 MB/20 files per entity by default; 20 MB/30 files for CIs). Empty files are rejected. Tenant-wide attachment count/bytes and storage quotas are additionally enforced from [`quotas.md`](quotas.md) (`422 quota_exceeded`).
- **Optional malware scanner hook.** `attachments.scanner` in `config/itsm/attachments.json` (`enabled`, `command`, `args` with `{file}`, `timeoutSeconds`, `failClosed`) runs a local executable without a shell (e.g. `clamscan --no-summary {file}`), bounded by timeout. Infected files fail with `422 attachment_infected`; scanner errors/timeouts fail closed with `422 attachment_scan_failed` by default or fail open with `scanStatus: error` metadata when `failClosed: false`. No antivirus binary is bundled or downloaded by core.
- **Audit trail.** Tenant `attachment_audit.json` (bounded, secret-free) records `uploaded`, `scanned`, `scan_rejected`, `downloaded`, `deleted`, `orphan_cleanup` and `retention_deleted` events. Admin roles can read it at `GET /api/attachments/audit?action=&attachmentId=&limit=`; operational audit is excluded from tenant exports and purged with the tenant.
- **Integrity on every download.** The SHA-256 digest and byte length are stored at upload and re-verified before bytes are served; a changed/tampered/missing blob fails closed with `attachment_integrity_failed`.
- **Safe download headers.** Downloads always use `Content-Disposition: attachment` (with RFC 5987 UTF-8 filename encoding and a sanitised ASCII fallback), `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer` and `Cross-Origin-Resource-Policy: same-origin`. Content is never rendered inline.
- **Filename/path handling.** Display filenames are stripped of paths/control characters and bounded in length; storage identifiers are generated server-side (`att_...`) and validated against a strict pattern before any filesystem operation. There is no path traversal surface.
- **Deletion rules.** The uploader may delete their own attachment; otherwise only an actor with the parent record's manage capability can delete it. Deletion removes both metadata and the blob. Metadata never exposes storage paths.

## Configuration

Base rules live in the `attachments` fragment `config/itsm/attachments.json`:

```json
{
  "attachments": {
    "maxBytes": 10485760,
    "maxPerEntity": 20,
    "allowed": [ { "id": "pdf", "extensions": ["pdf"], "mimes": ["application/pdf"], "contentType": "application/pdf" } ],
    "entities": { "ticket": { "label": "Incident", "maxBytes": 10485760, "maxPerEntity": 20 } }
  }
}
```

Adding an allowed type or changing limits is a configuration edit; no handler change is needed.

## API

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `/api/attachments?entityType=...&entityId=...` | List attachments for an accessible record plus limits and upload capability. |
| POST | `/api/attachments` | Multipart upload: fields `entityType`, `entityId`, `file`, optional `description`. |
| GET | `/api/attachments/{id}/download` | Authenticated, integrity-checked download as an attachment. |
| DELETE | `/api/attachments/{id}` | Remove an attachment (uploader or parent-record manager). |
| GET | `/api/attachments/audit` | Admin read model of upload/scan/download/delete/cleanup/retention audit events (`action`, `attachmentId`, `limit`). |

## Orphan cleanup and retention

`php bin/cleanup-attachments [--tenant=<slug|id>] [--dry-run] [--json]` scans tenant attachment blob directories and removes `att_*.bin` files that have no attachment metadata row; referenced blobs are never touched, dry-run previews candidates, and deletions are recorded in the attachment audit. Run it during maintenance windows; it rejects mutations on read-only stores.

`php bin/retention` handles age-based retention for attachments and other tenant data; see [`retention.md`](retention.md). Scanner status (`scanStatus`/`scanError`) is returned in attachment list/upload data and rendered in the shared attachment panel when available.

## Frontend behaviour

The shared `ui/attachments.js` panel is embedded in all workspace detail views and Sale Sail mail uses the same protected metadata/download endpoints. Agent lease payloads and inbound storage reuse `AttachmentService` content/MIME/magic checks, size/count limits, private blob storage and SHA-256 verification for `sale_sail_mail_message`. Uploads use multipart `FormData` with the CSRF header; downloads are fetched as blobs so API errors are shown as toasts and filenames are taken from the server's `Content-Disposition`; all metadata is escaped in the DOM. The demo seed includes two sample text attachments.
