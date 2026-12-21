# Render engine migration assessment

Date: 2026-12-21. Baseline: `f8d91db` plus the accompanying cleanup commits (`b7982f9`, `f8d91db`).

## Completed foundation

- Static HTML templates and a small escaping/slot runtime (`ui/view.js`) with `data-i18n` stable-key markers.
- Shared layout templates used by authenticated and public shells, plus component templates for badges, chips, alerts, empty states, info rows, stat cards, table cards and row-action wrappers.
- Semantic design tokens and component/plugin CSS split (`tokens.css`, `app.css`, `components.css`, `plugins.css`).
- Decoration descriptors and metadata-first domain decorators; all page-local `*Badge` helpers and `*_TONE(S)` maps gone from `pages/*.js`.
- Raw API value cleanup: KPI `metricFormats`/raw numbers/CSV units from metadata, raw change-template schedule fields, raw follow-up dates, raw PRINCE2 tolerance values/units without prose `message`, raw project-insight projection/target/cost values without server `message`/`note`/`fallbackNote`; email outbox raw status/kind codes without display labels/colors.
- Key-based browser i18n runtime/catalogs/selector/checker (194 keys × en/de/ru), plural helper, FormRenderer message-key support and metadata descriptor-key validation for mapped core ITSM lists.
- Standard list-screen helper + static descriptors; notifications/email log and Support queues migrated (server-side and client-side table modes).
- Unified `Intl` number/money/unit/short-date/hours/clock/SLA-target/humanize helpers and shared `normalizePagedRows`; project widgets and Sale Sail delegate to them; duplicated table loading skeletons use `renderTableSkeleton`.
- Shared SLA state decorator; superseded legacy `.tt-badge-neutral/muted` and unused `.tt-page*`/`.tt-plugin-page` CSS removed.
- Shared filter-bar component migrated on tickets/changes/problems/service-requests; link stat cards migrated for Sale Sail (inline `--bs-*` colour style removed); raw empty states migrated in ticket timeline, tables, knowledge, change calendar, improvement and services; timeline event titles localized from `events.<type>` keys.
- Raw API presentation pass complete: all legacy `*Label`/`*Color`/`*Icon` response fields and composite CI/catalogue labels removed across transformers, services, portal APIs and admin/plugin projections; browser metadata/decorators are the sole presentation mapping; `bin/migrate-remove-api-label-fields` rewrites stored approval/CI-snapshot labels offline; `docs/api-contract.md` records raw-value rules and the removal/migration policy.
- `npm run test:all`: 157 PHP tests, 163 DOM tests, `bin/i18n-check.mjs` (239 keys × en/de/ru, 95 referenced keys + metadata descriptor keys).

## A. Leftover legacy code and structures

### Page rendering
- 61 of 63 page modules still assemble page-specific HTML in JS template literals (notifications and support queues use descriptors). There are no detail/form/metadata page controllers yet; client-list mode is implemented in `list-screen`.
- ~168 `formatter:` callbacks remain across 22 pages. Most are composite row cards/stacked cells/action buttons, but some are plain dates, links, booleans or badges that should be `cell` descriptors or named cell components.
- No page-type templates for custom dashboard/board/editor/portal pages beyond the shared page layout; page-level repeated structures are still inline:
  - filter bars: 10 pages remain raw after migrating 4 pages to `renderFilterBar`
  - raw `tt-empty` blocks: 12 pages / 43 occurrences (batch migrated to `renderEmptyState`)
  - raw `tt-skeleton` loading blocks: 6 pages
  - raw `tt-chip` spans: 43 pages / 175 occurrences
  - Bootstrap alerts: 43 pages / 154 occurrences
  - raw `tt-card-head`/`tt-card-title` pairs: 41/43 pages
  - inline `style="..."` attributes: ~81 occurrences (mostly custom colour variables/widths)
- Shell chrome/sidebar/topbar remain JS template literals; only the page header/body and public layout shells use templates. Plugin sidebars are still string builders.
- Very large pages remain (`sale-sail.js`, `ticket-detail.js`, `work-plaza.js`, `platform.js`, `drawer-common.js`), mixing loading, state, markup and event wiring.

### i18n
- 239 keys cover shell chrome/navigation/theme/locale labels, static decorator labels, mapped core ITSM metadata descriptors and timeline event titles. Page prose, form metadata (1,024 label/help/placeholder/validation strings in `config/forms/*.json`), remaining metadata lists (roles, categories, channels, impacts, urgencies, asset environment/license/compliance, Sale Sail/Work Plaza/Doc Drawer lists), validation/error messages and timeline/email message prose are still English.
- `FormRenderer` supports message keys but existing config/forms are not migrated yet; the locale selector reloads the page rather than reactively re-rendering.
- `bin/i18n-check.mjs` validates static references, catalog/placeholder parity and mapped metadata descriptor keys; it does not yet scan form descriptors or dynamic key construction.

### API contract
- Legacy presentation fields are removed from API responses: stable IDs/codes and raw values are the contract; browser metadata/decorators resolve labels/tones/icons; `ViewService` rows, bank/outbox/project/portal/admin projections and CMDB reference options no longer ship display labels. Stored legacy approval labels and CI snapshot labels are migrated offline by `bin/migrate-remove-api-label-fields`.
- Timeline/event messages, validation/error prose, generated emails and several insight/summary strings remain server-language English (some are audit/internal fallback text).
- `ProjectService` forecast notes come from config; remaining preformatted unit/label strings should be audited when form/metadata keys are introduced.

### CSS
- ~86 CSS class names found in CSS are not referenced literally in JS/templates (some are dynamic tone classes like `tt-badge--${tone}`, so this is a candidate list, not all dead). Confirmed legacy/superseded: old `.tt-badge-neutral`/`.tt-badge-muted` styles, old `.tt-page`/`.tt-page-main`/`.tt-page-aside`/`.tt-plugin-page` layout classes from the earlier scaffold, and some old `.tt-cal-freeze`/`.tt-sla-info` variants.
- Pages still mix Bootstrap utility/colour classes (`bg-*`, `text-*`, `text-bg-*`, `--bs-*`) with semantic tokens; a few sale-sail stat cards still use `--bs-${tone}` inline.

## B. Near-duplicate elements and unification/simplification candidates

| Candidate | Current duplication | Proposed simplification |
| --- | --- | --- |
| Local helper functions across pages | 25 duplicated function names; examples: `formatClock` (ceremonies/standup), `formatTarget` (ticket-detail/ticket-new), `label`/`text` (operations/services), `sourceLabel` (improvement/sale-sail), `humanizeKey` (report-kpis/work-plaza), `normalizePage` (changes/problems/releases), `cardHtml` (feedback/unsubscribe), `renderTable`/`load`/`openEdit`/`openCreate` patterns | Move pure formatting/domain helpers to `ui/formatters.js` or domain modules; share page-controller primitives. |
| Empty states | `renderEmptyState` component, `ticket-widgets.emptyState`, `project-widgets.emptyBlock`, 50 raw `tt-empty` blocks | One `renderEmptyState` with optional action slot; migrate raw blocks and keep old exports as thin compatibility aliases only if needed. |
| Alerts/notices | `renderAlert` component used in a few places; 155 raw `.alert` blocks across pages/modals | Enforce `renderAlert` for standard notices; keep custom rich alerts as explicit local HTML only where genuinely bespoke. |
| Filter bars | 14 pages repeat `.tt-filter-bar`/`.tt-filter`/`.tt-filter-actions` structures | Add `renderFilterBar` with filter-control component and migrate list pages. |
| Skeletons/loading | 46 raw `tt-skeleton` snippets / loading cards | Add `renderSkeleton`/`renderLoadingCard` components. |
| Cards/headers | 160 `tt-card-head` and 195 `tt-card-title` occurrences; local stat/card helpers in sale-sail/public pages | Add `renderCard`/`renderSectionCard` and standard card header/actions slots; keep templates for special cards. |
| Badge/chip raw markup | 175 raw `tt-chip` spans and 312 `badge()` calls; `renderChip` component exists but few pages use it | Use `renderChip`/decoration descriptors for domain chips/tags; keep `badge()` for ad-hoc contextual flags or migrate to `renderBadge` descriptors. |
| Status/flag conditionals still in pages | SLA state badges in ticket/change/service-requests, Work Plaza active/feedback/approval badges, project ceremony record status, reports health status, dashboard SLA marker, Doc Drawer signature/manifest flags, PRINCE2 principles/roles | Create small domain decorators for SLA state, approval/boolean/verification flags and shared marker/status components. |
| Pricing formatting | `sale-sail.money`, Work Plaza `pricingChipsHtml`, categories `pricingLabel`, service-catalog/service profile pricing displays | Add shared `ui/pricing.js` formatter/chip renderer (token vs currency, per-seat, cadence) with one locale-aware implementation. |
| Date/time formatting | `core/dom.formatDateTime/formatDate/relativeTime/formatDuration`, `ui/formatters.formatShortDate/formatHours`, sale-sail `safeDate`, project-ceremony-records local `formatDateTime`, privacy `formatWhen` | Move all date/duration formatting into `ui/formatters.js` (or one shared module) and have `core/dom` re-export; remove page-local date helpers. |
| Error/public cards | `page-error.js` error cards, feedback/unsubscribe local `cardHtml`, drawer-common modal/error helpers | Shared `renderMessageCard`/`renderErrorCard` component with icon/tone/title/body/action slots. |
| Table formatters | 169 `formatter:` callbacks across 22 pages; repeated "stacked title + link + badges + sub" and "row actions" shapes | Build shared `ui/cells/` components (row link stack, stacked meta, action buttons) and descriptor names; keep `formatter` only for truly one-off cells. |
| Page shell/controller boilerplate | Repeated `renderShell` + loading/error + `initServerTable` in pages; `normalizePage` in 3 pages; client-side `renderTable` patterns in 6 pages | Extend `list-screen` with client-table and filter/filter-query modes; add `detail-screen`/`form-screen` controllers and descriptors for standard CRUD pages. |
| Server display labels vs client decorators | Resolved: API returns stable IDs/raw values; metadata carries base definitions and client decorators own presentation mapping. Remaining duplication is only within metadata/decorator fallback catalogs. | Keep metadata as the single label/icon source; use local decorator fallback catalogs only for controlled codes absent from metadata. |
| CSS tone classes vs Bootstrap utilities | Semantic `.tt-badge--*`/`.tt-chip--*` plus old `.tt-badge-neutral`/`.tt-badge-muted` and inline `--bs-*`/colour utility usage | Finish token-only components; remove superseded classes after all dynamic tone usage is mapped; move remaining inline colour styles to component variants. |
| Layout CSS leftovers | `.tt-page`, `.tt-page-main`, `.tt-page-aside`, `.tt-plugin-page` definitions no longer used by layouts | Remove once confirmed unused; keep only active shell/template primitives. |

## Recommended next sequence

1. **Finish API raw contract (remaining)**: convert errors/timeline events to codes + structured params; audit remaining config notes/prose fallbacks.
2. **i18n expansion**: key form metadata, base ITSM metadata IDs and common page actions/notices; add plural support and descriptor-key validation; convert shell sidebar/plugin sidebar strings.
3. **Shared primitives migration**: empty states, alerts, filter bars, skeletons, card headers, date/time/pricing helpers, SLA/flag decorators.
4. **Page controllers**: add client-list mode, filters, `detail-screen`, `form-screen`; migrate standard CRUD pages first; split the largest bespoke pages into components.
5. **Cleanup**: remove legacy CSS classes, migrate remaining inline styles/utility colour mixes, then rerun the assessment to shrink the duplicate list.
