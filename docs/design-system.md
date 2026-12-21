# Design system and render foundation

Tiny Tickets keeps its frontend dependency-free (vanilla ES modules, no bundler) while separating **structure, appearance, decoration and data**.

## Layers

1. **Design tokens** — `public/assets/css/tokens.css` defines semantic tone/background/foreground tokens (`--tt-tone-*`, soft variants) for dark/light themes and density. Tenant accent colour remains a CSS variable (`--tt-accent`) so theme changes never require JS re-rendering.
2. **Component CSS** — `public/assets/css/components.css` implements semantic component classes (`.tt-badge--danger`, `.tt-chip--info`, …). Templates and components refer to semantic classes, not raw palette utilities.
3. **HTML templates** — `public/assets/templates/layouts.html` and `components.html` contain native `<template>` blocks for page layouts and shared components. A designer can inspect page-type structure and component markup without reading page JS.
4. **Template runtime** — `public/assets/js/ui/view.js` loads the static template bundles once (browser-cached), clones templates and fills explicit markers. `app.js` awaits `ensureTemplates()` before routing; if loading fails, components fall back to built-in markup.
5. **Shared components** — `public/assets/js/ui/components.js` renders badges, chips, empty states, info rows and row-action wrappers from the templates. `core/dom.js` `badge()` delegates to the same component.
6. **Decoration layer** — `public/assets/js/ui/decoration.js` turns small descriptors such as
   `{ kind: 'badge', label, tone, icon }` or `{ kind: 'text', text }` into escaped HTML. Domain decorators in `public/assets/js/ui/decorators/` map stable IDs and raw row fields to descriptors (`incident.status`, `change.status`, `asset.lifecycle`, `release.status`, `workItem.status`, Sale Sail status/stage/offer status, …). Metadata entries win over API label fields so stable IDs are authoritative.
7. **Table integration** — bootstrap-table columns can declare `cell: { renderer: 'incident.status' }` or built-in renderers (`badge`, `chip`, `text`, `date`, `relativeTime`, `money`, `number`, `unit`) instead of inline HTML `formatter` callbacks. `ui/table.js` normalises `cell` columns through `createCellFormatter()`; bespoke cells can still use `formatter` as an explicit escape hatch.
8. **Client formatting** — `public/assets/js/ui/formatters.js` formats raw numbers, percentages, hours/minutes/days, money and currency with `Intl` at render time.

## Template markers

Templates use explicit, CSP-safe markers interpreted by `ui/view.js`:

| Marker | Behaviour |
| --- | --- |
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
- Base domain metadata carries stable IDs (for example `new`, `critical`, `in_use`); browser decorators resolve base labels/tones/icons from metadata first and keep tenant-authored labels literal.

Preformatted prose fields that remain in services (audit/event messages, validation messages, some insight notes) are fallback/audit text; new UI-facing decoration should use IDs/raw values and descriptors instead.

## Rules for new work

- Prefer a template or shared component over new inline badge/card markup in `pages/*.js`.
- Use domain decorators for status/priority/type/risk/lifecycle decoration; do not add page-local `*Badge` helpers or tone maps when a decorator can own the mapping.
- Table columns should use `cell` for decoration and plain values; keep `formatter` only for genuinely custom composite cells, and move reusable composite cells into `ui/` modules.
- Add semantic tone classes in `components.css`/tokens rather than inline colours in pages.
- Keep API values raw and unit metadata data-driven; format dates/numbers/units in JS.

## Current rollout

Migrated as initial slices: incident queue status/priority cells and shared incident/service workflow badges (`ticket-widgets.js`), change overview type/status/risk badges, asset register lifecycle/criticality cells and detail badges, release badges, and Scope Crepe project/work-item badges through `project-widgets.js`. The remaining pages can migrate incrementally to descriptors/decorators without changing their routes or APIs.

## Tests

- `tests/dom/design-system.test.mjs` covers template marker binding/escaping, semantic components, decoration descriptors, metadata-first decorators, declarative bootstrap-table cells and unit/money formatters.
- PHP tests assert KPI `metricFormats` raw metadata/CSV units, raw change-template schedule fields and raw Sale Sail follow-up dates.
- Existing DOM suite covers the migrated list pages and modals.
