# JSON API presentation contract

## Versioned OpenAPI contract and bot actors

The maintained OpenAPI 3.1 contract lives at [`docs/api/openapi.json`](api/openapi.json). It covers every active `/api` route registered by modules, bearer/session authentication, request/response envelopes, error schema (`error.code`/`message`/`details`), pagination/filter/sort parameters, workflow status codes and `x-tiny-tickets-authorization` metadata generated from the same core policy registry used at runtime (`x-tiny-tickets.policy` per operation links routes to object types, operations and permissions). The generator and route-coverage check are dependency-free:

```bash
php bin/openapi.php --write   # regenerate docs/api/openapi.json after route/policy changes
php bin/openapi.php --check   # fail on missing/extra routes, invalid structure or policy drift
```

The check runs in the PHP test suite and `npm run test:all` (via `npm run test:openapi`) using only PHP standard library code (no runtime or dev dependencies). Route classification comes from `RoutePolicyCatalog`: every active module route is mapped to its policy object type/operations or explicitly marked `public`, `auth` or `dynamic` (attachments are evaluated by their owning entity policy), so the coverage report fails when a route is added, removed or left without an operation. Raw workflow/priority/impact/urgency/category/channel/resolution-code enums are generated from `config/itsm/incidents.json` into the spec components. API-only bot/service actor setup, least-privilege roles/queue scopes, bearer-token recipes for incident search/inspect/assign/route/status/comment/resolve, error handling and audit attribution are documented in [`docs/api/bot-actors.md`](api/bot-actors.md). Bots are ordinary API-only tenant users; sidecar AI assistants, model calls and suggestion feeds are explicitly out of scope. See [#9](https://github.com/wenzler/tiny-tickets/issues/9) for the bot actor API contract and the core authorization milestone for the policy model.


Tiny Tickets treats the JSON API as a **data and capability boundary**, not as a presentation layer. The browser (or any other client) owns localization, themes, badges, icons and value formatting.

## Field-level permissions and administration metadata

Sensitive field facets are configured in `config/itsm/fields.json` and evaluated server-side by `FieldAccessService`. Incident, service-request, contract and user admin payloads include an explicit `fieldAccess` map (`{facet: {read, write}}`) and list any fields omitted for the caller in `redactedFields`. Redacted keys are absent from the payload rather than masked. Internal timeline events/internal notes are filtered without `internalNotes` read, contract terms/commercial fields are redacted independently and contract mutations require contract-terms write access; requester/self read exceptions are reflected in ticket/service-request access maps. `GET /api/auth/context` exposes `meta.fieldPermissions` (facet definitions, field lists, permission names and evaluated access) and `meta.delegatedAdminAreas` for delegated-administration assignment forms. Delegated administrators use `core:delegated_admin` assignments with `scopeType: "admin_area"` and `scopeId: users|groups|mail|audit`; area guards are enforced on APIs and Administration metadata/navigation, and successful mutating requests emit `delegated_admin_action` audit events. See [`authorization-hardening.md`](authorization-hardening.md) for the full facet/area contract and response headers/session cookie configuration.

## Tenant realms, login and control plane

- **Tenant resolution before auth:** `/t/<slug>/...` path prefix, configured host/domain/subdomain (`tenants.json` `domains` or `<slug>.<host>`), `tenant`/`tenantSlug` query parameter, or login body `tenant`. `GET /api/auth/session` returns pre-auth `loginContext` (tenant branding/logo/login message/domains and enabled modules) without tenant business data; `GET /api/auth/tenants` lists public workspaces for shared-host selectors.
- **Duplicate emails and tenant-scoped sessions:** the same email may exist in multiple tenants; login resolves the account inside the selected tenant (ambiguous shared-host login returns `401 invalid_credentials`). Sessions are path-scoped for `/t/<slug>/` realms and reject cross-tenant session use; platform principals can switch only to tenants covered by their tenant-administrator grants (compatibility master administrators can switch to any tenant).
- **Realm split:** platform control-plane routes live under `/api/control/...` (tenant registry, provisioning, backup/restore, storage profiles) and return `403 realm_mismatch` when called under a tenant path or tenant query realm. Tenant APIs remain under `/api/...` in the resolved tenant realm.
- **Tenant storage APIs:** `GET/PUT /api/tenants/{id}/storage`, `POST /api/tenants/{id}/storage/test` (assigned tenant with `core:admin.storage`, tenant list/`all_tenants` grants, or platform administrator) and `/api/control/tenants/{id}/storage*` (platform administrator). Responses expose only public profile summaries (`defaultVolume`, `blobStore`, `appBindings`); credentials/DSNs are write-only, encrypted at rest and never returned. Changing backend/volume/app-binding path requires `confirmStorageReset: true` and starts a fresh volume (`409 storage_reset_confirmation_required` otherwise).
- **Backup/restore:** `POST /api/control/tenants/{id}/backup` / `POST /api/tenants/{id}/backup` returns a `tiny-tickets-tenant-backup` v1 package with SHA-256 checksum; `POST /api/control/tenants/restore` (platform administrator) restores into a fresh tenant volume with optional storage profile/app bindings and initial tenant administrator handover. See [`storage.md`](storage.md).

## Scoped incident search (`GET /api/tickets`)

`GET /api/tickets` returns only incidents visible to the caller's tenant/permission scope. Query parameters: `search` (max 200 chars), `status`/`statuses`, `priority`, `category`, `groupId`/`groupIds`, `assigneeId`, `unassigned`, `assetId`, `openedBy`/`reportedById`, `majorIncident`, `archived=exclude|include|only` (default `exclude`), `from`/`to` (`YYYY-MM-DD` or ISO-8601 UTC), `sort`, `order`, `limit` (1-100) and `offset`. OpenAPI defines the `Search`, `Archived`, `From`, `To`, `Status`, `Limit`, `Offset`, `Sort` and `Order` parameters.

- **Exact lookup:** a full reference matching the configured ticket prefix plus digits (e.g. `INC-000123`) or a ticket id (`tkt_...`) is an indexed lookup across active and archived records, bypassing the default recent window; `archived=only` still restricts to archive if explicitly requested.
- **Default term search:** without date bounds, `search` covers active records created within `config/itsm/incidents.json` `searchRecentDays` (90 days). SQLite uses FTS5 and PostgreSQL uses tsvector/GIN token-prefix matching; JSON keeps bounded small-scale substring matching. Tokens are case-insensitive and all tokens must match.
- **Historical/archive opt-in:** explicit `from`+`to` date bounds enable active historical term search; `archived=include|only` term search requires both dates. A one-sided date bound with `search`, unbounded archive term search, reversed/invalid dates, unknown `archived` values, ranges exceeding `searchMaxRangeDays` (default 3660) or overly long search text return `422 validation_failed` with `details.fields` (e.g. `from`, `to`, `archived`, `search`). Structured filters without `search` allow a single date bound.
- **Determinism/capabilities:** results use stable tie-breakers and bounded pagination; exact date/structured/term paths rely on SQL indexes/partition pruning on SQL backends. `GET /api/auth/context`/`GET /api/health` expose `fullTextHistorySearch` (`false` JSON, `true` SQLite/PostgreSQL) and `archivePartitions` in `storage`. The Tickets UI exposes From/To date filters and the Archived selector. See [`storage.md`](storage.md) for the full storage/search contract.

## Rules

1. **Raw values only** in payloads: numbers stay numbers (or `null`), dates remain ISO-8601 strings, money keeps `amount` + `currency`, measurements keep the numeric value plus `unit` code, percents use a numeric value plus `unit: "percent"`/`precision` metadata.
2. **Stable IDs/codes** identify controlled values (`status: "new"`, `priority: "high"`, `type: "incident"`). Clients resolve labels/tones/icons from metadata or client decorator catalogs.
3. **No preformatted prose for display fields**: do not embed units/dates/currency into a `value`/`label` property (for example no `"4 h"`, `"Mon 21 Dec"`, or tolerance `message` strings). Structured message codes + params belong in API; clients compose sentences.
4. **Metadata carries formats** when a metric needs rendering info (`metricFormats: { unit, precision, label }` in reports). CSV/email exports are presentation artifacts and may format values from that same metadata.
5. **Tenant-authored data** (names, custom labels, descriptions, comments) is returned literally as data and never translated by the system.
6. **Errors and prose fields** stay readable and structured at the same time: errors carry a stable `error.code`, HTTP status and structured `details`/`details.fields`/`details.fieldErrors`; notice/event/acknowledgement responses add stable codes or structured `meta`/`params` while retaining readable English `message`/`summary` fields. Clients localize known codes/fields and fall back to the server English so API consumers lose no information.
7. **No HTML in API display fields**. Clients escape all data before inserting it into DOM.

## Current implementation status

### Raw / structured now

- KPI reports (`GET /api/reports/kpis`, `/api/reports/definitions`): raw numeric values + `metricFormats` (`unit`, `precision`, `label`); CSV export derives units from the same metadata.
- Change templates: raw `scheduleDay`, `scheduleStartTime`, `scheduleDurationMinutes`; no `scheduleLabel`.
- Sale Sail follow-up calendar: raw `date` values; no preformatted weekday labels.
- PRINCE2 tolerances: raw `actual`, `threshold`, `unit`, `currency`, `status`; no preformatted `message`.
- Project insights / sprint burndown: raw projection/target/velocity/cost fields; no `message`, `note` or `fallbackNote` strings.
- Email outbox (`GET /api/notifications`): raw `kind`, `status`, mask/error/attempt fields; no `kindLabel`, `statusLabel` or `statusColor`; the browser resolves kind/status decoration.
- Actorless provider credentials and remote provider endpoints: credential metadata exposes `actorless`/`actorType`/`credentialId` and never secret hashes; token responses for actorless principals expose `actorType: "app"`, `actorless: true` and no user `id`/`email`/`sub`; platform provider-endpoint responses expose sanitized `{baseUrl, allowedHosts, requireHttps, verifyTls, allowPrivateHosts, timeoutSeconds, maxResponseBytes, maxRetries, retryBackoffMs, hasCredentials, active}` metadata only (no encrypted credentials/config). Outbound HTTP failures use stable `provider_*` error codes with `details.correlationId` and attempt counts.
- Personal notification inbox (`/api/me/notifications`): own-scoped stable `type` codes + safe scalar `params`/`reference`/`actionHref` and read timestamps only; no note/reply bodies, secrets or admin outbox fields. Entries are excluded from tenant export/clone/backup and purged on tenant deletion.
- Attachments keep numeric byte sizes; timestamps are ISO UTC; monetary Sale Sail reports keep `{currency, value, weighted}`.
- Project forecast config prose `note` was removed from project/forecast payloads; the overview renders localized method copy (`projects.forecast.method`).
- Form template payloads (`/api/meta/forms/{name}`) carry localized copy blocks (`{en,de,ru}`) directly inside field/section/form definitions; the browser resolves the active locale without a locale API. Technical literals and user data remain plain values.
- Ticket/change timeline events keep structured `meta` (`from`/`to`, `resolutionCode`, `field`, `fromName`/`toName`, `status`, `reason`, etc.); the browser composes common event prose from `timeline.*` keys and metadata, using server `message` only when no structured sentence applies.
- API errors expose stable `code` + HTTP status + `details`/`details.fields`; validation responses also include `details.fieldErrors` (`{code, params}`) for common rules, and `i18n/errors.js`/`HttpClient` localize both summary codes and known field errors, while unknown/specific codes and unmatched field validation text fall back to `error.message`/field messages. Catalogued browser messages cover every statically emitted `HttpException` code.
- Structured prose now ships alongside readable English fallback: privacy acknowledgement includes `messageCode: "privacy_request_received"`; privacy audit events include safe `meta` (and use `type` + `meta` in the browser with stored `summary` fallback); Work Plaza service-request timeline events include `type` + `meta`; routing preview no-match returns `messageCode: "routing_no_match"`; Sale Sail lead detail includes `assistantPromptState` (`{code, params}`); Work Plaza inventory events include structured `params`; server validation describer handles common form-definition/import/date/size/status rules while unmatched prose stays readable English.
- Outbound email and notification templates are durable server-rendered artifacts and remain separate from browser catalogs; recipient language policy is a server mail concern with English fallback, not browser locale negotiation.
- Knowledge quality payloads expose raw review and feedback fields: articles include `ownerId`/`ownerName`, `reviewIntervalDays`, `reviewDueAt`, `lastReviewedAt`, `reviewState` (`overdue|due_soon|ok|none`), `feedbackSummary` (`total`, `helpful`, `notHelpful`, `helpfulPercent`, comments/count), `linkedIncidentCount`, `versionCount` and (detail, published end-user only) signed `feedbackToken`; ticket detail/list rows expose `knowledgeArticleIds` and `knowledgeArticles` (requester projections retain only published `end_user` links). Version snapshots return raw content/status/source arrays; feedback submission returns `{submitted, helpful, summary}`. See [`knowledge-quality.md`](knowledge-quality.md).

### Removed presentation compatibility fields

The breaking-contract pass removed the legacy display fields from API responses. Clients must use the stable IDs/codes plus the metadata bundle and browser decorators:

- Ticket/change/asset/project/sprint/work-item/approval/PIR/release/SLA-alert/drawer/portal responses no longer include `statusLabel`, `priorityLabel`, `priorityShortLabel`, `categoryLabel`, `subcategoryLabel`, `channelLabel`, `impactLabel`, `urgencyLabel`, `typeLabel`, `riskLabel`, `lifecycleLabel`, `criticalityLabel`, `environmentLabel`, `roleLabel`, `scopeLabel`, `outcomeLabel`, `verificationResultLabel`, `handlerLabel`, `kindLabel`, `providerLabel`, `leadLabel`, `opportunityLabel`, `offerTypeLabel`, `catalogItemLabel`, `resolutionCodeLabel`, `principalLabel` or matching `*Color`/`*Icon` fields.
- Composite CI option/reference labels (`"CI-0001 - Name (Type)"`, `"CI-0001 - Name"`) were removed from CMDB options and Work Plaza CI references; clients compose them from `ciNumber`, `name` and metadata `assetTypes`.
- `AssetTransformer::toOption()` returns raw `id`, `ciNumber`, `name`, `type`, `lifecycleStatus`, `active`; asset editors/metadata consumers compose labels client-side.
- `ViewService` result rows return raw `status`, `priority`, entity fields (`category`, `type`, `catalogueItemName`, `environment`, etc.) without preformatted label/colour/meta fields; the Views page resolves badges and secondary text from them. Section labels remain user-authored data only.
- Approval steps expose raw `approverType`/`approverId` and a resolved `approverName` only for user/group references; role names and tones come from metadata. Approval lists no longer ship step `statusLabel`.
- Drawer access entries, project ACL entries and direct project assignments return raw `role`/`principalType`/`principalId`; the UI resolves names and role labels from metadata and directory lists.
- Service request detail returns the raw catalogue key plus the immutable `catalogueItemName` snapshot instead of a preformatted `catalogItemLabel`; CI snapshots store raw `{id, ciNumber, name, type}` only.
- Sale Sail offers/activities return raw `offerType`, `status`, `leadId`, `opportunityId` and `opportunityName`; lead display names and offer type labels come from metadata.
- Metadata, tenant-authored fields and form/category definitions still use `label` as data (`meta.*`, form fields/options, catalogue categories, option lists, plugin manifest `railShortLabel`/`railIcon`). User-entered fields such as improvement-action `sourceLabel` and drawer signing `keyLabel`, plus tenant `brandColor`, are domain data rather than presentation compatibility fields. Emails/exports remain presentation artifacts and may format labels from metadata.

### Offline migration for stored presentation fields

Existing JSON tenant data that still contains legacy approval labels or composite CI snapshot labels is rewritten offline with:

```bash
php bin/migrate-remove-api-label-fields --dry-run
php bin/migrate-remove-api-label-fields
```

The script removes `approverLabel`/`statusLabel` from `approvals.json` steps and composite `label` properties from CI snapshot objects inside `service_requests.json` (including archived request files). It is idempotent and must run before upgrading the runtime; the application has no runtime compatibility reader for these fields.

Audit/email prose is intentionally server-stored for durable records; clients render event `type` + structured `meta`/stable keys when available and keep server text as an archive fallback. Validation/error messages remain fallback prose keyed by stable error codes/field names.

## Endpoint reference notes

Human-readable endpoint notes moved from the former README live in [`api/endpoint-notes.md`](api/endpoint-notes.md); the generated [`api/openapi.json`](api/openapi.json) remains the normative route and policy contract.
