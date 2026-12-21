# JSON API presentation contract

Tiny Tickets treats the JSON API as a **data and capability boundary**, not as a presentation layer. The browser (or any other client) owns localization, themes, badges, icons and value formatting.

## Rules

1. **Raw values only** in payloads: numbers stay numbers (or `null`), dates remain ISO-8601 strings, money keeps `amount` + `currency`, measurements keep the numeric value plus `unit` code, percents use a numeric value plus `unit: "percent"`/`precision` metadata.
2. **Stable IDs/codes** identify controlled values (`status: "new"`, `priority: "high"`, `type: "incident"`). Clients resolve labels/tones/icons from metadata or client decorator catalogs.
3. **No preformatted prose for display fields**: do not embed units/dates/currency into a `value`/`label` property (for example no `"4 h"`, `"Mon 21 Dec"`, or tolerance `message` strings). Structured message codes + params belong in API; clients compose sentences.
4. **Metadata carries formats** when a metric needs rendering info (`metricFormats: { unit, precision, label }` in reports). CSV/email exports are presentation artifacts and may format values from that same metadata.
5. **Tenant-authored data** (names, custom labels, descriptions, comments) is returned literally as data and never translated by the system.
6. **Errors** carry a stable `error.code`, HTTP status and structured `details`/`details.fields`; clients display localized text by code/field where available and may show `error.message` only as a fallback.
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

### Deprecated compatibility fields (planned removal)

The following presentation fields still ship for compatibility and older clients, but the browser does not rely on them when metadata/IDs are available:

- Ticket/change/asset/project work-item transformers: `statusLabel`, `priorityLabel`, `priorityShortLabel`, `categoryLabel`, `subcategoryLabel`, `channelLabel`, `impactLabel`, `urgencyLabel`, `typeLabel`, `riskLabel`, `lifecycleLabel`, `criticalityLabel`, `environmentLabel`, and matching `*Color`/`*Icon` fields.
- Generic grouped labels built in transformers/services: `environmentLabel`, `locationLabel`, `label` composite option labels (e.g. CI option `"CI-0001 · Name (Type)"`), `groupNames`/`roleLabel` options and `ViewService` cross-entity display labels.
- Server prose that remains in audit/timeline events (`TimelineEvent.message`), validation/error `message` fallbacks, generated emails and `ProjectService` forecast `note` (configuration help text).

Migration policy: new endpoints must not add preformatted presentation fields; UI migration replaces remaining fallback reads with stable IDs/metadata, after which deprecated transformer fields can be removed in a breaking-contract pass with tests and client updates. Audit/email prose is intentionally server-stored for durable records; clients may render event `type` + structured `meta` when available and keep server text as an archive fallback.
