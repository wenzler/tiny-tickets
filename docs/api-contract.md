# JSON API presentation contract

Tiny Tickets treats the JSON API as a **data and capability boundary**, not as a presentation layer. The browser (or any other client) owns localization, themes, badges, icons and value formatting.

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
- Attachments keep numeric byte sizes; timestamps are ISO UTC; monetary Sale Sail reports keep `{currency, value, weighted}`.
- Project forecast config prose `note` was removed from project/forecast payloads; the overview renders localized method copy (`projects.forecast.method`).
- Form template payloads (`/api/meta/forms/{name}`) carry localized copy blocks (`{en,de,ru}`) directly inside field/section/form definitions; the browser resolves the active locale without a locale API. Technical literals and user data remain plain values.
- Ticket/change timeline events keep structured `meta` (`from`/`to`, `resolutionCode`, `field`, `fromName`/`toName`, `status`, `reason`, etc.); the browser composes common event prose from `timeline.*` keys and metadata, using server `message` only when no structured sentence applies.
- API errors expose stable `code` + HTTP status + `details`/`details.fields`; validation responses also include `details.fieldErrors` (`{code, params}`) for common rules, and `i18n/errors.js`/`HttpClient` localize both summary codes and known field errors, while unknown/specific codes and unmatched field validation text fall back to `error.message`/field messages. Catalogued browser messages cover every statically emitted `HttpException` code.
- Structured prose now ships alongside readable English fallback: privacy acknowledgement includes `messageCode: "privacy_request_received"`; privacy audit events include safe `meta` (and use `type` + `meta` in the browser with stored `summary` fallback); Work Plaza service-request timeline events include `type` + `meta`; routing preview no-match returns `messageCode: "routing_no_match"`; Sale Sail lead detail includes `assistantPromptState` (`{code, params}`); Work Plaza inventory events include structured `params`; server validation describer handles common form-definition/import/date/size/status rules while unmatched prose stays readable English.
- Outbound email and notification templates are durable server-rendered artifacts and remain separate from browser catalogs; recipient language policy is a server mail concern with English fallback, not browser locale negotiation.

### Removed presentation compatibility fields

The breaking-contract pass removed the legacy display fields from API responses. Clients must use the stable IDs/codes plus the metadata bundle and browser decorators:

- Ticket/change/asset/project/sprint/work-item/approval/PIR/release/SLA-alert/drawer/portal responses no longer include `statusLabel`, `priorityLabel`, `priorityShortLabel`, `categoryLabel`, `subcategoryLabel`, `channelLabel`, `impactLabel`, `urgencyLabel`, `typeLabel`, `riskLabel`, `lifecycleLabel`, `criticalityLabel`, `environmentLabel`, `roleLabel`, `scopeLabel`, `outcomeLabel`, `verificationResultLabel`, `handlerLabel`, `kindLabel`, `providerLabel`, `leadLabel`, `opportunityLabel`, `offerTypeLabel`, `catalogItemLabel`, `resolutionCodeLabel`, `principalLabel` or matching `*Color`/`*Icon` fields.
- Composite CI option/reference labels (`"CI-0001 · Name (Type)"`, `"CI-0001 - Name"`) were removed from CMDB options and Work Plaza CI references; clients compose them from `ciNumber`, `name` and metadata `assetTypes`.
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
