# Design system and render foundation

Tiny Tickets keeps its frontend dependency-free (vanilla ES modules, no bundler) while separating **structure, appearance, decoration and data**.

## Layers

1. **Design tokens** - `public/assets/css/tokens.css` defines semantic tone/background/foreground tokens (`--tt-tone-*`, soft variants) for dark/light themes and density. Tenant accent colour remains a CSS variable (`--tt-accent`) so theme changes never require JS re-rendering.
2. **Component CSS** - `public/assets/css/components.css` implements semantic component classes (`.tt-badge--danger`, `.tt-chip--info`, ...). Templates and components refer to semantic classes, not raw palette utilities.
3. **HTML templates** - `public/assets/templates/layouts.html` and `components.html` contain native `<template>` blocks. `tt-page-layout` and `tt-public-layout` are used by `ui/shell.js` for authenticated and public pages (falling back to built-in markup if templates fail to load); shared component templates cover badges, chips, empty states, info rows, stat cards and row actions. A designer can inspect page-type structure and component markup without reading page JS.
4. **Template runtime** - `public/assets/js/ui/view.js` loads the static template bundles once (browser-cached), clones templates and fills explicit markers. `app.js` awaits `ensureTemplates()` before routing; if loading fails, components fall back to built-in markup.
5. **Shared components** - `public/assets/js/ui/components.js` renders badges, chips, alerts, empty states (including optional actions/data attributes/rich content), info rows, KPI/link stat cards, section cards, skeletons, filter bars, table cards and row-action wrappers from templates. `core/dom.js` `badge()` delegates to the same component. Shared date/money/hours/unit/pricing formatting lives in `ui/formatters.js` and `ui/pricing.js`; `ui/detail-screen.js` and `ui/form-screen.js` provide standard loading/error/mount controllers for detail and page-form screens.
   - **Personal notification inbox and appearance** - the topbar bell dropdown is rendered by `ui/shell.js` and hydrated by `ui/notification-inbox.js` with stable event presentation metadata in the locale catalogs; the theme switcher lives in the user dropdown (`data-theme-toggle` preserved) while public layouts keep their standalone toggle.
6. **Decoration layer** - `public/assets/js/ui/decoration.js` turns small descriptors such as
   `{ kind: 'badge', label, tone, icon }` or `{ kind: 'text', text }` into escaped HTML. Domain decorators in `public/assets/js/ui/decorators/` map stable IDs and raw row fields to descriptors for incidents/major incidents, changes/releases, assets, Scope Crepe projects/work items/ceremonies/sprints/PRINCE2, Sale Sail leads/ratings/stages/offers/mail/companies/contracts, Work Plaza requests, Doc Drawer workflow/manifests/connectors, privacy requests, knowledge, improvement/PIRs, problems, service requests, outbox notifications, customers, operations severity/priority/workflow status and Skywriter infrastructure statuses (`skywriter.status`). Metadata entries win over API label fields so stable IDs are authoritative. Page-local `*Badge` helpers and `*_TONE(S)` maps have been removed from `pages/*.js`.
7. **Table integration (bootstrap-table.com)** - bootstrap-table columns can declare `cell: { renderer: 'incident.status' }` or built-in renderers (`badge`, `chip`, `text`, `date`, `relativeTime`, `money`, `number`, `unit`) instead of inline HTML `formatter` callbacks. `ui/table.js` normalises `cell` columns through `createCellFormatter()`; bespoke cells can still use `formatter` as an explicit escape hatch.
   - **Growing tables MUST use Bootstrap Table:** every collection/list table that can grow beyond a small fixed summary (more than about five rows, API-backed records, inventories, history/audit/operations, alerts, billing, settings collections, or any list users can filter/search) must be rendered with Bootstrap Table (`initDataTable`/`initServerTable` via `ui/table.js`, bundled locally from bootstrap-table.com; never a CDN) with search, sorting and pagination. A hand-written plain HTML table is only allowed for genuinely small fixed summary/key-value/preview sets. The same rule applies to every built-in app and plugin list, including all Skywriter pages; progressive adapters may enhance rendered semantic tables before action binding, but must keep row `data-*` hooks and leave search/sort/pagination active.
   - **Approved table patterns** - every data list uses one of these two structures; do not mix them:
     - **Bootstrap Table (data lists):** `<section class="tt-card tt-table-card">` with optional `.tt-card-head`, then a `<div class="tt-card-body tt-card-body-flush">` containing only `<table id="..."></table>` for `initDataTable`/`initServerTable`. Do not wrap the placeholder in `.table-responsive` (Bootstrap Table renders its own scroll container); filter bars or empty states belong outside the flush body. `.tt-table-card` clips the rounded card corners, and `app.css` gives the generated toolbar inside a flush body side/bottom spacing (`0 16px 12px`) because `.tt-card-head` already supplies the top spacing; headless table cards receive a small `12px` toolbar top offset.
     - **Small plain table (fixed summaries only):** `<section class="tt-card tt-table-card">` with optional `.tt-card-head`, then a padded `<div class="tt-card-body">` containing `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0">...</table></div>`. Never use `.tt-card-body-flush` for a plain table, and never use a plain table for a growing data list. Every plain table inside a card must carry `tt-table`; `app.css` makes `.tt-card .table` backgrounds transparent so Bootstrap's default table background cannot leak through, while `.tt-table` keeps borders/header styling consistent with Bootstrap Table lists.
   - **Table cards, filter bars, link stat cards, alerts, empty states, loading skeletons and section cards** use shared templates/components (`renderTableCard`, `renderFilterBar`, `renderLinkStatCard`, `renderAlert`, `renderEmptyState`, `renderTableSkeleton`/`renderLoadingCard`, `renderSkeletonLines`, `renderCard`). All standard page list filter bars, page empty states and page skeleton placeholders use these components; JS-managed hidden error containers and genuinely bespoke rich alerts remain explicit inline markup.
   - **Detail and form controllers** - `createDetailScreen`/`loadDetailScreen` and `createFormScreen`/`mountFormScreen` standardize shell loading, error handling and FormRenderer mounting; migrated pages include problem/change/release details and incident/change create pages.
   - **Visual request form fields editor** - `ui/request-fields-editor.js` is a standalone modal launched from Add/Edit catalogue item; it edits the field list visually (label/name/type/width/required/default/placeholder/help, type-specific validation constraints, select options, CI type filters, reorder/duplicate/delete), previews with FormRenderer, and writes `formFields` JSON back to `#cat-fields` on save. An EN/DE/RU button group in the editor footer switches the language for localized label/help/placeholder/empty-option/option copy; missing translations start preset with the English content and are saved as `{ en, de, ru }` blocks. `ServiceCatalogService` validates non-empty/unique options and localized text blocks.
   - **Form input normalization** - form field descriptors can set `"uppercase": true` for codes/keys, `"lowercase": true` for lowercase identifiers, or `"slug": true` (with `lowercase`) for URL-safe slugs; `FormRenderer` normalizes initial/set values, converts typed input while keeping the cursor, slugifies on change/blur/validation, and syncs normalized values into form values before client pattern validation and submit. Currently enabled for Project key, Drawer key, Team/group short code, Customer organisation code and Tenant slug; backend services also normalize and validate authoritatively (`Input::slugify`, `TenantService`, `SetupService`, transfer/clone).

   - **Standard list screens** can be described in static `public/assets/pages/*.json` descriptors (title/subtitle/actions/intro/table keys and settings). `ui/page-descriptors.js` loads/registers them; `ui/list-screen.js` renders the shell, alert, table card and bootstrap-table with caller-supplied columns/fetch, supporting both server-fetch and client tables (`mode: "client"` / `data` + `setRows`). Migrated pages: Notifications/email log and Support queues; bespoke screens stay JS page modules.
   - Shared pure helpers in `ui/formatters.js` (`formatClock`, `formatTargetMinutes`, `humanizeKey`, date/money/unit formatters) and `ui/data-shapes.js` (`normalizePagedRows`) replace page-local copies; table loading skeletons use `renderTableSkeleton()`.
8. **Autocomplete fields** - form fields whose options are entity/reference lookups or can grow large (`sites`, `clusters`, `hosts`, `projects`, `customers`, `contracts`, `networks`, `subnets`, `storage pools`, `secret refs`, `guest images`, etc.) must use `type: "autocomplete"` backed by a data-driven `optionsSource` so users can typeahead-filter instead of scrolling long selects. Small fixed vocabularies (status, priority, mode, protocol) stay `select`. Adaptive selects may switch to autocomplete above the configured threshold, but entity pickers should be explicit `autocomplete` fields; keep server-side validation, hidden canonical IDs, dependent `filterByField`/`parentField` refresh and existing-value fallback intact.
9. **Client formatting** - `public/assets/js/ui/formatters.js` formats raw numbers, percentages, hours/minutes/days, money and currency with `Intl` at render time.

## Template markers

Templates use explicit, CSP-safe markers interpreted by `ui/view.js`:

| Marker | Behaviour |
| --- | --- |
| `data-i18n="key"` | Sets translated `textContent` from stable message catalogs. |
| `data-i18n-attr="name:key; ..."` | Sets translated attributes from stable message keys. |
| `data-tt-data-attrs="prop"` | Sets validated `data-*` attributes from a props object. |
| `data-tt-text="prop"` | Sets `textContent` (DOM escapes HTML by default). |
| `data-tt-class="prop"` | Adds whitespace-separated class tokens. |
| `data-tt-attr="name:prop; ..."` | Sets attributes; `href`/`src` values with unsafe schemes are neutralised. |
| `data-tt-if="prop"` | Removes the element when the property is falsy. |
| `data-tt-slot="name"` | Replaces children with a trusted node/array/HTML slot. |
| `data-tt-html="prop"` | Explicit trusted HTML property. |

There is no expression language, inline handler or `eval`.

## API formatting contract

- JSON values remain raw: numeric KPI/domain values are numbers (or `null`), timestamps are ISO 8601, money/units carry separate `unit`/`currency` fields.
- `GET /api/reports/kpis` and `/api/reports/definitions` expose `metricFormats` (`{ unit, precision, label }`) from `config/itsm/reports.json`; the KPI page formats units client-side. CSV export derives its unit column from the same metadata.
- Change templates expose raw `scheduleDay` / `scheduleStartTime` / `scheduleDurationMinutes`; the templates page formats the recurring window client-side (no server `scheduleLabel` string).
- Sale Sail follow-up calendar days expose raw `date` values; the page formats weekday/day labels with `Intl`.
- PRINCE2 tolerances expose raw `actual` / `threshold` / `unit` / `currency` and `status`; the governance page composes escalation/warning text client-side.
- Project delivery insights expose structured projection, target-comparison, velocity-trend and cost fields; the project overview and sprint review pages compose explanatory prose client-side (no server `message`/`note`/`fallbackNote` strings).
- Base domain metadata carries stable IDs (for example `new`, `critical`, `in_use`); browser decorators resolve base labels/tones/icons from metadata first and keep tenant-authored labels literal.

Timeline event prose composes client-side from stable `type` + structured `meta` for common ticket/change events (`timelineEventMessage`), keeping server prose as archive fallback. Validation/error envelopes carry `code` + `details.fields` and known codes localize client-side (`i18n/errors.js`); field-level validation prose remains fallback text. New UI-facing decoration should use IDs/raw values and descriptors instead.

## Rules for new work

- Prefer a template or shared component over new inline badge/card markup in `pages/*.js`.
- Use domain decorators for status/priority/type/risk/lifecycle decoration; do not add page-local `*Badge` helpers or tone maps when a decorator can own the mapping.
- Table columns should use `cell` for decoration and plain values; keep `formatter` only for genuinely custom composite cells, and move reusable composite cells into `ui/` modules.
- New table screens must follow the approved table patterns above: **growing collection/list tables must use Bootstrap Table** in `.tt-table-card` flush bodies with search/sort/pagination; plain tables with `tt-table` in padded card bodies are only for small fixed summaries/previews. Do not add page-local table background overrides. Use `autocomplete` for entity-reference/large form option sources.
- Add semantic tone classes in `components.css`/tokens rather than inline colours in pages.
- Keep API values raw and unit metadata data-driven; format dates/numbers/units in JS.
- Navigation/menu items, tabs, buttons and field labels follow Microsoft Writing Style Guide sentence-style capitalization and concise imperative actions: capitalize the first word and proper nouns only (`Virtual machines`, `Storage`, `Networks`, `Add site`, `Create virtual machine`, `Open console`, `Sign in`), not title case or all caps; no trailing punctuation; use an ellipsis only when a command requires more input in a dialog. Keep proper nouns (`Skywriter`, `Tiny Tickets`, `ILO`, `KVM`, `Ceph`, `OVN`) unchanged across en/de/ru.

## Current rollout

All page-local domain badge helpers and tone maps are migrated to decorators and shared components: incidents/dashboard/detail, changes/releases/calendar/templates, assets/CMDB, services/operations, problems, knowledge, improvement/PIRs, privacy, customers, notifications, Work Plaza, Sale Sail, Skywriter (sentence-case shell, operations/plans/site-cells/usage/approvals and settings including HA/fencing status), and Scope Crepe projects/work items/planning/standup/ceremonies/PRINCE2. Layout templates drive the authenticated and public shell; stat cards and info rows use shared components. Remaining table `formatter` callbacks are genuinely composite cells (row links, stacked meta, action buttons) and can be moved to named cell components incrementally.

## Tests

- `tests/dom/design-system.test.mjs` covers template marker binding/escaping/i18n, semantic components (badge/chip/alert/stat-card/info-row/table-card), decoration descriptors, metadata-first decorators, declarative bootstrap-table cells, unit/money formatters, stable-key locale switching, descriptor-driven list screens and the approved table card/CSS patterns (flush Bootstrap Table toolbar spacing, transparent plain-table backgrounds, `tt-table` usage).
- PHP tests assert KPI `metricFormats` raw metadata/CSV units, raw change-template schedule fields, raw Sale Sail follow-up dates and raw PRINCE2/project-insight values without preformatted prose.
- DOM tests cover data-driven FormRenderer `uppercase` field normalization/validation and the migrated list pages and modals.
- `bin/i18n-check.mjs` validates referenced static message keys and en/de/ru catalog/placeholder parity.
