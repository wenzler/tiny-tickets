# Render engine migration assessment

Date: 2026-12-21. Baseline: `f8d91db` plus the cleanup/design-system commits through `f918150` and the current migration pass.

## Completed foundation

- Static HTML templates and a small escaping/slot runtime (`ui/view.js`) with `data-i18n` stable-key markers.
- Shared layout templates used by authenticated and public shells, plus component templates for badges, chips, alerts, empty states, info rows, stat cards, table cards and row-action wrappers.
- Semantic design tokens and component/plugin CSS split (`tokens.css`, `app.css`, `components.css`, `plugins.css`).
- Decoration descriptors and metadata-first domain decorators; all page-local `*Badge` helpers and `*_TONE(S)` maps gone from `pages/*.js`.
- Raw API value cleanup: KPI `metricFormats`/raw numbers/CSV units from metadata, raw change-template schedule fields, raw follow-up dates, raw PRINCE2 tolerance values/units without prose `message`, raw project-insight projection/target/cost values without server `message`/`note`/`fallbackNote`; email outbox raw status/kind codes without display labels/colors.
- Key-based browser i18n runtime/catalogs/selector/checker (1,749 keys × en/de/ru), plural helper, reactive locale re-render, FormRenderer message-key support, all 55 form descriptors keyed (1,381 form keys), visual editor keys and metadata/form descriptor validation.
- Standard list-screen helper + static descriptors; notifications/email log and Support queues migrated (server-side and client-side table modes).
- Unified `Intl` number/money/unit/short-date/hours/clock/SLA-target/humanize helpers and shared `normalizePagedRows`; project widgets and Sale Sail delegate to them; duplicated table loading skeletons use `renderTableSkeleton`.
- Shared SLA state decorator; superseded legacy `.tt-badge-neutral/muted` and unused `.tt-page*`/`.tt-plugin-page` CSS removed.
- Shared filter-bar component migrated on all 14 list pages; link stat cards migrated for Sale Sail; all 12 pages of raw empty states migrated to `renderEmptyState` (49 calls); all page loading skeletons migrated to `renderTableSkeleton`/`renderLoadingCard`; all visible alerts now use `renderAlert` and 136 raw chips migrated to `renderChip` with rich content/data-attribute slots (only hidden JS target containers remain inline); timeline event titles localized from `events.<type>` keys and common sentences compose from structured event `meta`.
- Raw API presentation pass complete: all legacy `*Label`/`*Color`/`*Icon` response fields and composite CI/catalogue labels removed across transformers, services, portal APIs and admin/plugin projections; browser metadata/decorators are the sole presentation mapping; `bin/migrate-remove-api-label-fields` rewrites stored approval/CI-snapshot labels offline; `docs/api-contract.md` records raw-value rules and the removal/migration policy.
- API error envelopes localize known stable codes in the browser (`i18n/errors.js`); common ticket/change timeline sentences compose from structured event `meta` + metadata with server prose as archive fallback; project forecast config `note` removed from API responses.
- `npm run test:all`: 157 PHP tests, 166 DOM tests, `bin/i18n-check.mjs` (1,749 keys × en/de/ru, 1,526 referenced keys + form/metadata descriptor keys).

## A. Leftover legacy code and structures

### Page rendering
- 61 of 63 page modules still assemble page-specific HTML in JS template literals (notifications and support queues use descriptors; detail/form controllers are used by problem/change/release detail and incident/change create pages). Standard detail/form controllers and client-list mode exist; broader CRUD page migration remains incremental.
- ~168 `formatter:` callbacks remain across 22 pages. Most are composite row cards/stacked cells/action buttons, but some are plain dates, links, booleans or badges that should be `cell` descriptors or named cell components.
- No page-type templates for custom dashboard/board/editor/portal pages beyond the shared page layout; page-level repeated structures are still inline:
  - filter bars: 0 raw (14 migrated to `renderFilterBar`)
  - raw `tt-empty` blocks: 0 raw (49 `renderEmptyState` calls)
  - raw `tt-skeleton` loading blocks: 0 raw pages (9 `renderTableSkeleton` calls + loading cards)
  - raw `tt-chip` spans: 38 occurrences across 23 pages (136 migrated to `renderChip` with rich content/data-attribute slots); remaining are mostly dynamic-class/interpolated anchors
  - Bootstrap alerts: 10 hidden JS error containers remain raw; all visible notices use `renderAlert`
  - raw `tt-card-head`/`tt-card-title` pairs: 40/43 pages
  - table `formatter:` callbacks: 161 across 22 pages (common mono/muted/textMain/booleanBadge/chip cells migrated to declarative `cell` renderers)
- Shell chrome/sidebar/topbar remain JS template literals; only the page header/body and public layout shells use templates. Plugin sidebars are still string builders.
- Very large pages remain (`sale-sail.js`, `ticket-detail.js`, `work-plaza.js`, `platform.js`, `drawer-common.js`), mixing loading, state, markup and event wiring.

### i18n
- 1,749 keys cover shell chrome/navigation/theme/locale labels, static decorator labels, mapped core ITSM metadata descriptors, timeline event titles/sentences, API error codes, the visual request-form editor and all 55 form descriptors (1,381 keys). Page prose, remaining metadata lists (roles, categories, channels, impacts, urgencies, asset environment/license/compliance, Sale Sail/Work Plaza/Doc Drawer lists), validation/error prose and timeline/email message prose are still English.
- `FormRenderer` and `modal.js` resolve form/section/field/option/description keys; extracted form entries currently carry English baseline values in `de`/`ru` and need translation refinement. The locale selector now re-renders the current route reactively without a full reload.
- `bin/i18n-check.mjs` validates static references, form descriptor `*Key` references, dynamic visual-editor field-type keys, catalog/placeholder parity and mapped metadata descriptor keys; dynamic key construction outside the editor remains a candidate for stronger checks.

### API contract
- Legacy presentation fields are removed from API responses: stable IDs/codes and raw values are the contract; browser metadata/decorators resolve labels/tones/icons; `ViewService` rows, outbox/project/portal/admin projections and CMDB reference options no longer ship display labels. Stored legacy approval labels and CI snapshot labels are migrated offline by `bin/migrate-remove-api-label-fields`.
- Known API error codes localize client-side; common timeline status/change/assignment/resolution events compose from structured `meta` + metadata with server messages as archive fallback; project forecast config `note` was removed from API output.
- Remaining server-language prose: field-level validation/error messages (need per-rule codes/params), unknown/legacy timeline and email templates, and some insight/summary fallback text.

### CSS
- Legacy `.tt-badge-neutral`/`.tt-badge-muted` and `.tt-plugin-page` rules are gone; `.tt-page-head/title/subtitle/actions` remain active shell styles. `.tt-sla-info` and `.tt-cal-freeze` are dynamic tone/event classes and remain intentionally.
- Pages still mix Bootstrap utility/colour classes (`bg-*`, `text-*`, `text-bg-*`, `--bs-*`) with semantic tokens; 15 inline styles remain for dynamic progress/rack geometry, dynamic colour variables and a colour swatch. Static pre-wrap/max-width/border/icon-size styles moved to component CSS utilities.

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
| Pricing formatting | Resolved for catalogue/Work Plaza: shared `ui/pricing.js` (`formatPricingLine`, `formatItemPricing`, `pricingLinesForItem`); Sale Sail still has local money helper for code-prefixed amounts. | Use shared pricing helpers for any remaining catalog/product displays and keep money formatting in `formatters.js`. |
| Date/time formatting | Mostly unified: project-ceremony-records/privacy use `ui/formatters` UTC helpers; attachments use `core/dom.formatDateTime`; sale-sail `safeDate` remains a thin timezone/date-only wrapper. | Move remaining wrapper helpers into `ui/formatters.js` if they grow; keep one shared date/duration implementation. |
| Error/public cards | `page-error.js` error cards, feedback/unsubscribe local `cardHtml`, drawer-common modal/error helpers | Shared `renderMessageCard`/`renderErrorCard` component with icon/tone/title/body/action slots. |
| Table formatters | 169 `formatter:` callbacks across 22 pages; repeated "stacked title + link + badges + sub" and "row actions" shapes | Build shared `ui/cells/` components (row link stack, stacked meta, action buttons) and descriptor names; keep `formatter` only for truly one-off cells. |
| Page shell/controller boilerplate | `ui/detail-screen.js` and `ui/form-screen.js` now standardize detail/form loading/error/mounting (used by problem/change/release details and incident/change create pages); standard CRUD/list pages still repeat shell/table boilerplate. | Extend descriptors/controllers to more standard CRUD pages and add filter-query descriptors where useful. |
| Server display labels vs client decorators | Resolved: API returns stable IDs/raw values; metadata carries base definitions and client decorators own presentation mapping. Remaining duplication is only within metadata/decorator fallback catalogs. | Keep metadata as the single label/icon source; use local decorator fallback catalogs only for controlled codes absent from metadata. |
| CSS tone classes vs Bootstrap utilities | Semantic `.tt-badge--*`/`.tt-chip--*` plus old `.tt-badge-neutral`/`.tt-badge-muted` and inline `--bs-*`/colour utility usage | Finish token-only components; remove superseded classes after all dynamic tone usage is mapped; move remaining inline colour styles to component variants. |
| Layout CSS leftovers | `.tt-page`, `.tt-page-main`, `.tt-page-aside`, `.tt-plugin-page` definitions no longer used by layouts | Remove once confirmed unused; keep only active shell/template primitives. |

## Recommended next sequence

1. **Translation and remaining prose**: translate the new form metadata entries in `de`/`ru`; add per-rule validation codes/params so field errors localize; localize remaining page prose and metadata lists; extend dynamic-key checking.
2. **Continue controller/primitives rollout**: migrate remaining standard CRUD/list pages to `list-screen`/descriptors or `detail-screen`/`form-screen`; migrate composite table cells into shared `ui/cells` components; migrate remaining raw cards/chips to `renderCard`/`renderChip` descriptors.
3. **Finish bespoke alert/card cleanup**: convert the remaining 28 rich alerts where shared slot markup fits; migrate repeated card headers to `renderCard`; reduce the 159 `tt-card-head` and 174 raw `tt-chip` counts.
4. **Split large workspaces**: break up `sale-sail.js`, `ticket-detail.js`, `work-plaza.js`, `platform.js` and `drawer-common.js` into components/controllers.
5. **Re-run assessment**: track remaining metrics after the controller/primitives rollout.
