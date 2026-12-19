# Privacy request centre (GDPR data-subject requests)

Tiny Tickets keeps the `#/privacy` page as a public trust centre and adds an actionable privacy request centre for requesters and authorised privacy handlers. This is a workflow and record-keeping aid, not a legal compliance certification; the operating organisation remains responsible for its privacy notices, identity-verification standards, retention schedule, legal holds and response quality.

## Policy configuration

`config/itsm/privacy.json` (`privacy`) controls installation-wide policy defaults:

- `responseTargetDays` (default 30) - response deadline used when a request is received;
- `exportExpiryDays` (default 7) - lifetime of a generated subject export bundle and its signed download link;
- `includeInternalNotes` (default false) - whether staff exports include internal notes by default (staff can override per export when policy allows);
- `rateLimitMax` / `rateLimitWindowMinutes` (default 5 requests per 15 minutes per email + source IP);
- `contactEmail` - optional privacy contact override; falls back to the tenant support email;
- `allowLegalHoldOverride` (default true) - allows an explicit, reasoned override when erasure matches a record under legal hold;
- `requestTypes` - data-driven request type options (access, portability, erasure, rectification, restriction, objection, consent withdrawal, complaint and other).

`app:tiny_tickets:privacy.manage` is held by tenant administrators and the dedicated `app:tiny_tickets:privacy_officer` Privacy Officer role (configured in `config/itsm/roles.json` / `permissions.json`). Only holders can view or manage the staff queue.

## Public intake and verification

- `GET /api/privacy/request-options?tenant=<slug>` returns the public tenant name/support/privacy contact, request types, response target and policy summary. Authenticated users use their tenant; public links carry `tenant=<slug>`.
- `POST /api/privacy/requests` accepts name, email, type, optional incident references, details and preferred contact. A hidden honeypot field (`website` / `url`) returns a generic acknowledgement without storing a request. Validation errors are field-scoped (`422 validation_failed`); repeated submissions from the same email + IP return `429 rate_limited`.
- The response is a generic acknowledgement with a reference and no requester personal data; it does not reveal whether an email already exists. The service stores only the request details and writes an audited `submitted` event.
- An acknowledgement email is queued through the outbox (`privacy_request_received`) containing only the reference and a signed link to `#/privacy?tenant=<slug>&request=<reference>&token=<signed-token>`. Tokens are HMAC-SHA256 signed with the application secret and contain tenant, request id, purpose and expiry (no personal data).
- Signed request/status tokens allow requester status tracking (`GET /api/privacy/requests/status?token=...`) showing reference, type, status, submitted date, verification state, due date, overdue indicator, outcome message, requester-visible progress events and export download availability. Internal handler notes, requester email/details, incident references and other people's data are never exposed. No personal data is disclosed until the email identity is verified (`POST /api/privacy/requests/verify`), which is idempotent and records verification metadata/audit and a generic `privacy_request_verified` email. Staff can also verify manually with a recorded method/note.

## Staff queue and lifecycle

- `GET /api/privacy/requests` lists requests with status/type/search/overdue filters, counts, ages and due/overdue indicators; `GET /api/privacy/requests/{id}` returns details, linked-record preview, export metadata (without raw bundle), restrictions, audit history and permissions. Requests are tenant-scoped and all staff endpoints require `app:tiny_tickets:privacy.manage` (`403` otherwise; another tenant returns `404`).
- Statuses: `submitted`, `identity_pending`, `verified`, `in_progress`, `awaiting_requester`, `completed`, `rejected`, `withdrawn`. `PATCH /api/privacy/requests/{id}` supports actions:
  - `update_status` (validated transitions; identity must be verified before progressing to verified/in_progress/awaiting/completed; sets completed/rejected/withdrawn timestamps, outcome message and requester notification),
  - `verify` (manual verification with method/note),
  - `extend` (1-90 days and mandatory reason), `clock_stop` / `clock_resume` (reason required; paused days are added back to the deadline on resume),
  - `note` (internal audit note never shown to the requester),
  - `apply_rectification` (before/after field audit across matching tickets, service requests, contacts, accounts and the request),
  - `apply_restriction` / `lift_restriction` (updates privacy restrictions and processing flags),
  - `withdraw_consent` (disables email updates for matching tickets/email),
  - `release_export` (releases a prepared export with a signed short-lived download link and email).
- Every transition, note, export action and processing action appends an audit event with actor, timestamp, visibility (`requester` or `internal`) and metadata. Terminal requests cannot transition further (`409 privacy_invalid_transition`).

## Subject export bundle

- `POST /api/privacy/requests/{id}/export` (`prepareExport`, requires verified identity) builds a server-side JSON bundle (`schema: tiny-tickets-privacy-subject-export-v1`) from current tenant data only: matching tickets (requester details, description, status, public replies, timeline events, attachments, resolution notes when internal notes are permitted), matching service requests, outbox messages addressed to the subject or matched tickets, feedback responses, customer contacts, a sanitised account profile (never password hashes or API tokens), requester-supplied attachment content (base64) and the privacy request itself. Other requesters' records are excluded; internal notes/events are excluded unless `includeInternalNotes` is enabled by policy/input.
- The bundle is stored on the request with `preparedAt`, `preparedBy`, `expiresAt`, `includeInternalNotes`, `releasedAt`, download counts and download event audit history. Staff can review it with `GET /api/privacy/requests/{id}/export` and re-prepare/redact before release.
- `release_export` queues a generic `privacy_export_ready` email with a signed short-lived download link. `GET /api/privacy/requests/export?token=...` downloads the bundle while valid, records download events, and returns `410 privacy_export_expired` after expiry; unverified/unreleased/expired requests never expose a download link.

## Erasure and anonymisation

- `POST /api/privacy/requests/{id}/erasure/preview` returns affected counts/records (tickets, service requests, contacts, account, outbox messages, feedback, attachments) and linked legal holds; `POST .../erasure/execute` requires a prior preview, explicit `confirm: true` and verification.
- Legal-hold tickets block execution (`409 privacy_legal_hold`) unless `overrideLegalHold: true` with a mandatory `overrideReason` (when policy allows), recorded as an internal `legal_hold_override` audit event.
- Execution irreversibly anonymises matching ticket requesters (`Deleted requester`, `@redacted.invalid` placeholder), redacts the subject's name/email from ticket/service-request content, comments and timeline metadata, replaces requester comment author names, redacts matching outbox messages, clears feedback comments/consent, deactivates and anonymises matching contacts/accounts (clearing password hashes, tokens and group memberships), removes requester attachments and blobs, and retains non-personal service/audit records plus the privacy request audit. Notifications to the request's verified email are generic and contain no personal data.

## Rectification, restriction, objection and consent

- Rectification applies allowed field corrections (`name`, `email`, `phone`, `jobTitle`, `location`) to matching tickets, service requests, contacts and account, records before/after snapshots in the audit event, updates the request contact, adds ticket timeline events and sends a generic progress notification.
- Restriction adds the subject email to tenant file `privacy_restrictions.json`, sets `processingRestricted` on matching ticket requesters and contacts, adds timeline/audit events and suppresses outbound notification composition (`NotificationService::queue`, service-request updates and SLA alerts check restrictions); lifting removes the restriction and flags.
- Consent withdrawal sets `notifyRequester = false` on matching tickets with an `email_unsubscribed` public timeline event and suppresses outbound email through the restriction file. Objection/complaint handling is tracked through status, outcome messages and internal notes.

## API summary

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `/api/privacy/request-options` | Public policy/request type/contact options for `tenant=<slug>` |
| POST | `/api/privacy/requests` | Public request intake (honeypot + rate limiting, generic acknowledgement) |
| GET | `/api/privacy/requests/status?token=` | Signed requester status view (redacted) |
| POST | `/api/privacy/requests/verify` | Verify email with signed token |
| GET | `/api/privacy/requests/export?token=` | Signed short-lived requester export download |
| GET | `/api/privacy/requests` | Staff queue (`privacy.manage`) |
| GET | `/api/privacy/requests/{id}` | Staff detail, audit history, linked preview and export metadata |
| PATCH | `/api/privacy/requests/{id}` | Status/verify/extend/clock/note/rectification/restriction/consent/export release actions |
| POST | `/api/privacy/requests/{id}/verify` | Manual staff identity verification |
| POST/GET | `/api/privacy/requests/{id}/export` | Prepare or download export for staff review |
| POST | `/api/privacy/requests/{id}/erasure/preview` | Erasure preview and legal-hold check |
| POST | `/api/privacy/requests/{id}/erasure/execute` | Two-step confirmed erasure/anonymisation |
| GET | `/api/privacy/requests/{id}/links` | Linked data preview |

## Data files, transfer, deletion and UI

- Tenant files `privacy_requests.json` (requests, audit, temporary export bundle, rate limits) and `privacy_restrictions.json` (email restrictions) are included in full tenant export/clone with fresh request ids/references, remapped actors, export bundles stripped and restrictions copied; both files are purged by cascade tenant deletion.
- `#/privacy` renders the public/auth request form, signed-token status card, and (for privacy managers) the staff queue and request detail modal with status/outcome editor, extend/clock controls, export prepare/release/download, erasure preview + confirmation/legal-hold override, restriction controls, rectification editor and audit history.
- Demo fixtures seed requests covering access, portability, erasure, rectification, restriction, objection, complaint, consent withdrawal, rejected, withdrawn, pending verification, verified, in-progress and overdue states, including a completed/anonymised incident and a released export.
