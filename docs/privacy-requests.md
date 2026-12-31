# Governance privacy centre and data-subject requests

The privacy request centre is part of the built-in **Governance** app. `#/privacy` is a dedicated, sidebar-free privacy page for all workspace apps: signed-in users reach it from the universal user dropdown (**Privacy & data**) and get a tenant-branded page with **Back to app**, language and theme controls; public users get the neutral privacy request page with sign-in/request status links. Authorised privacy handlers work the cross-app request queue in **Governance -> Privacy & data rights** (`#/governance/privacy`). There is no Trust sidebar section; the user dropdown is the cross-app entry point. This is a workflow and record-keeping aid, not a legal compliance certification; the operating organisation remains responsible for its privacy notices, identity-verification standards, retention schedule, legal holds and response quality.

## Policy configuration

`config/itsm/privacy.json` (`privacy`) controls installation-wide policy defaults:

- `responseTargetDays` (default 30) - response deadline used when a request is received;
- `exportExpiryDays` (default 7) - lifetime of a generated subject export bundle and its signed download link;
- `includeInternalNotes` (default false) - whether staff exports include internal notes by default (staff can override per export when policy allows);
- `rateLimitMax` / `rateLimitWindowMinutes` (default 5 requests per 15 minutes per email + source IP);
- `contactEmail` - optional privacy contact override; falls back to the tenant support email;
- `allowLegalHoldOverride` (default true) - allows an explicit, reasoned override when erasure matches a record under legal hold;
- `requestTypes` - data-driven request type options (access, portability, erasure, rectification, restriction, objection, consent withdrawal, complaint and other).

## Roles, permissions and migration

`app:governance:privacy.manage` is the dedicated privacy handler capability. It is held by tenant administrators, `app:governance:manager` and the dedicated `app:governance:privacy_officer` Privacy Officer role (app-owned `app:governance:role_pack.core` declared in `GovernanceAppModel`; legacy config roles/permissions removed in #147). Only holders can view or manage the staff queue. Privacy officers do not automatically gain general governance lifecycle management.

The legacy `app:tiny_tickets:privacy_officer` role and `app:tiny_tickets:privacy.manage` permission were replaced deliberately when the centre moved into Governance. Existing installations migrate persisted user role assignments and API-token abilities offline with the idempotent script:

```bash
php bin/migrate-governance-privacy-roles --dry-run   # preview
php bin/migrate-governance-privacy-roles             # apply while stopped/after backup
```

The script supports `--data-dir`, `--sqlite`, and rewrites `app:tiny_tickets:privacy_officer` -> `app:governance:privacy_officer` and `app:tiny_tickets:privacy.manage` -> `app:governance:privacy.manage`. There is no runtime legacy-role shim.

## Cross-app provider architecture

`PrivacyRequestService` coordinates the Governance privacy workflow (public `/api/privacy/*` routes are explicit public AppModel routes and staff `/api/governance/privacy/*` routes are authenticated AppModel methods in `GovernanceAppModel`, bound through `GovernanceAppProvider` with a thin `PrivacyController` facade while keeping stable public paths) and delegates all app/account/archive data access to `TinyTickets\Contracts\PrivacySubjectProviderInterface` implementations registered in `PrivacySubjectProviderRegistry` (`src/App.php`). Each action creates an immutable `PrivacySubject` snapshot (tenant, email, name and linked tenant user ids) so a change made by one provider cannot hide records in another. Providers implement preview/lookup, export, erasure, rectification, restriction and consent hooks; the registry composes counts, links, holds and report sections without Governance knowing app repositories.

Registered providers:

| Provider id | Coverage |
| --- | --- |
| `tiny_tickets` | Incidents, service requests, customer contacts, outbox messages, feedback and attachments; ticket `legalHold` flags surface as erasure holds; permission/consent suppression updates ticket and contact flags. |
| `doc_drawer` | Active drawer spaces, nodes, immutable revisions, comments, files/blobs and snapshot manifests. Erasure redacts titles/content/comments, removes subject-uploaded file records and unreferenced blobs, and re-hashes affected revisions/manifests. |
| `scope_crepe` | Projects (lead/member links), work items/comments/events, sprints, standups, ceremony sessions and delivery history events. |
| `sale_sail` | Companies, contacts, leads, opportunities, offers, activities, mail threads and mail messages. Removing subject emails/names also redacts CRM text and thread participants. |
| `work_plaza` | User product/subscription inventory entries and their event history. |
| `archive_stages` | Stage-1 near-line and stage-2 long-term archive records and Doc Drawer packages via `DataLifecycleService`, including cross-stage re-seal/checksum updates and archive holds. |
| `core` | Tenant user accounts: sanitised profile export (never password hashes/API tokens/secret hashes), erasure deactivation/anonymisation with credentials, tokens, assignments and directory memberships cleared, and profile rectification. |

Ticket embedded legal holds and central archive/retention holds are merged and de-duplicated in previews; any matching hold blocks erasure until an explicit policy-permitted override with a mandatory reason. Restriction/consent sets the tenant-wide `privacy_restrictions.json` email suppression and propagates flags through supporting providers. Outbound Tiny Tickets notifications and Sale Sail outbound mail send/retry/lease paths refuse restricted recipients (`409 privacy_restricted_recipient` for interactive Sale Sail mail).

## Public intake and signed links

Public links and token flows are stable (`#/privacy?tenant=<slug>&request=<reference>&token=<signed-token>`):

- `GET /api/privacy/request-options?tenant=<slug>` returns the public tenant name/support/privacy contact, request types, response target and policy summary. Authenticated users use their tenant; public links carry `tenant=<slug>`.
- `POST /api/privacy/requests` accepts name, email, type, optional incident references, details and preferred contact. A hidden honeypot field (`website` / `url`) returns a generic acknowledgement without storing a request. Validation errors are field-scoped (`422 validation_failed`); repeated submissions from the same email + IP return `429 rate_limited`.
- The response is a generic acknowledgement with a reference and no requester personal data; it does not reveal whether an email already exists. The service stores only the request details and writes an audited `submitted` event.
- An acknowledgement email is queued through the outbox (`privacy_request_received`) containing only the reference and a signed link to `#/privacy?...`. Tokens are HMAC-SHA256 signed with the application secret and contain tenant, request id, purpose and expiry (no personal data).
- Signed request/status tokens allow requester status tracking (`GET /api/privacy/requests/status?token=...`) showing reference, type, status, submitted date, verification state, due date, overdue indicator, outcome message, requester-visible progress events and export download availability. Internal handler notes, requester email/details, incident references and other people's data are never exposed until verification. `POST /api/privacy/requests/verify` is idempotent and records verification metadata/audit and a generic email; staff can also verify manually with a recorded method/note.
- `GET /api/privacy/requests/export?token=...` downloads a released export while the short-lived token/bundle is valid, records download events and returns `410 privacy_export_expired` after expiry.

## Governance staff queue and lifecycle

Staff endpoints moved under `/api/governance/privacy/...`:

- `GET /api/governance/privacy/requests` lists requests with status/type/search/overdue filters, counts, due/overdue indicators and registered provider metadata; `GET /api/governance/privacy/requests/{id}` returns details, cross-app linked preview (counts, item list and per-provider summaries), export metadata (without raw bundle), restrictions, audit history and permissions. Requests are tenant-scoped; all staff endpoints require `app:governance:privacy.manage` (`403` otherwise; another tenant returns `404`).
- Statuses: `submitted`, `identity_pending`, `verified`, `in_progress`, `awaiting_requester`, `completed`, `rejected`, `withdrawn`. `PATCH /api/governance/privacy/requests/{id}` supports actions:
  - `update_status` (validated transitions; identity must be verified before progressing to verified/in_progress/awaiting/completed; sets completed/rejected/withdrawn timestamps, outcome message and requester notification),
  - `verify` (manual verification with method/note),
  - `extend` (1-90 days and mandatory reason), `clock_stop` / `clock_resume` (reason required; paused days are added back to the deadline on resume),
  - `note` (internal audit note never shown to the requester),
  - `apply_rectification` (before/after field audit across all registered providers and the request),
  - `apply_restriction` / `lift_restriction` (updates restrictions and processing flags across providers/archive stages),
  - `withdraw_consent` (disables email updates, suppresses outbound email and appends ticket/public events),
  - `release_export` (releases a prepared export with a signed short-lived download link and email).
- Every transition, note, export action and processing action appends a request audit event with actor, timestamp, visibility (`requester` or `internal`) and metadata. Terminal requests cannot transition further (`409 privacy_invalid_transition`).

## Subject export bundle

- `POST /api/governance/privacy/requests/{id}/export` (`prepareExport`, requires verified identity) builds a server-side JSON bundle (`schema: tiny-tickets-privacy-subject-export-v1`, additive provider fields) from current tenant data only across every registered provider. Sections include `tickets`, `serviceRequests`, `outboxMessages`, `feedback`, `contacts`, `attachments`, `account`, `archive`, `docDrawer`, `scopeCrepe`, `saleSail`, `workPlaza` and `privacyRequest`, plus a `providers` summary map. Other requesters' records and credentials are excluded; internal notes/events are excluded unless `includeInternalNotes` is enabled by policy/input. Subject-supplied file contents are base64 encoded where applicable.
- The bundle is stored on the request with `preparedAt`, `preparedBy`, `expiresAt`, `includeInternalNotes`, `releasedAt`, download counts and download event audit history. Staff can review it with `GET /api/governance/privacy/requests/{id}/export` and re-prepare/redact before release.
- `release_export` queues a generic `privacy_export_ready` email with a signed short-lived download link. Unverified/unreleased/expired requests never expose a download link.

## Erasure and anonymisation

- `POST /api/governance/privacy/requests/{id}/erasure/preview` returns affected counts/records across all providers and linked legal holds (`409`-blocking flags); `POST .../erasure/execute` requires a prior preview, explicit `confirm: true` and verification.
- Legal-hold tickets, central archive holds and other provider holds block execution (`409 privacy_legal_hold`) unless `overrideLegalHold: true` with a mandatory `overrideReason` (when policy allows), recorded as an internal `legal_hold_override` audit event.
- Execution irreversibly anonymises/redacts matching records across all providers: Tiny Tickets requesters/content/outbox/feedback/attachments, core account credentials/tokens/assignments, Doc Drawer content/comments/subject-uploaded files, Scope Crepe project/work-item/delivery text and membership, Sale Sail CRM/mail text and addresses, Work Plaza inventory identity fields and archive stage-1/stage-2 records/packages. Non-personal service and audit records plus the privacy request audit are retained. Notifications to the request's verified email are generic and contain no personal data.

## Rectification, restriction, objection and consent

- Rectification applies allowed field corrections (`name`, `email`, `phone`, `jobTitle`, `location`) across all providers and the account, records before/after snapshots in the audit event, updates structured text/records and re-hashes affected Doc Drawer revisions/manifests and archive packages, then sends a generic progress notification.
- Restriction adds the subject email to tenant file `privacy_restrictions.json`, propagates flags to providers/archive stages and suppresses outbound notification composition; Sale Sail mail send/retry/lease paths refuse restricted recipients. Lifting removes the restriction and flags.
- Consent withdrawal disables email updates on matching Tiny Tickets incidents, sets a public timeline event, suppresses outbound email through the restriction file and updates provider-specific consent state where supported. Objection/complaint handling is tracked through status, outcome messages and internal notes.

## API summary

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `/api/privacy/request-options` | Public policy/request type/contact options for `tenant=<slug>` |
| POST | `/api/privacy/requests` | Public request intake (honeypot + rate limiting, generic acknowledgement) |
| GET | `/api/privacy/requests/status?token=` | Signed requester status view (redacted) |
| POST | `/api/privacy/requests/verify` | Verify email with signed token |
| GET | `/api/privacy/requests/export?token=` | Signed short-lived requester export download |
| POST | `/api/privacy/unsubscribe` | Withdraw email updates for one incident via signed token |
| GET | `/api/governance/privacy/requests` | Staff queue and registered provider coverage (`app:governance:privacy.manage`) |
| GET | `/api/governance/privacy/requests/{id}` | Staff detail, audit history, cross-app linked preview and export metadata |
| PATCH | `/api/governance/privacy/requests/{id}` | Status/verify/extend/clock/note/rectification/restriction/consent/export release actions |
| POST | `/api/governance/privacy/requests/{id}/verify` | Manual staff identity verification |
| POST/GET | `/api/governance/privacy/requests/{id}/export` | Prepare or download export for staff review |
| POST | `/api/governance/privacy/requests/{id}/erasure/preview` | Cross-app erasure preview and legal-hold check |
| POST | `/api/governance/privacy/requests/{id}/erasure/execute` | Two-step confirmed cross-app erasure/anonymisation |
| GET | `/api/governance/privacy/requests/{id}/links` | Cross-app linked data preview |

## Data files, transfer, deletion and UI

- Tenant files `privacy_requests.json` (requests, audit, temporary export bundle, rate limits) and `privacy_restrictions.json` (email restrictions) are included in full tenant export/clone with fresh request ids/references, remapped actors, export bundles stripped and restrictions copied; both files are purged by cascade tenant deletion. No new provider data files are added: providers operate on each app's existing tenant documents and blobs.
- `#/privacy` renders a dedicated sidebar-free page (no app shell, app sidebar or app rail) with neutral/tenant branding, privacy information, request form, signed-token status card, language/theme controls, **Back to app** for signed-in users or sign-in for public users, and (for privacy handlers) a link to the Governance queue. `#/governance/privacy` renders the Governance sidebar with provider coverage chips, the staff queue (filters, due/overdue) and request detail modal with status/outcome editor, extend/clock controls, export prepare/release/download, cross-app erasure preview + confirmation/legal-hold override, restriction controls, rectification editor and audit history. The privacy module no longer contributes a Trust nav section.
- Demo fixtures seed requests covering access, portability, erasure, rectification, restriction, objection, complaint, consent withdrawal, rejected, withdrawn, pending verification, verified, in-progress and overdue states, including a completed/anonymised incident and a released export.
