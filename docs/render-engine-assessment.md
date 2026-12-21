# Render engine migration assessment

Date: 2026-12-21. Baseline: `f8d91db` plus the cleanup/design-system commits through `2d2dab2` and the current localization/primitives pass.

## Completed foundation

- Static HTML templates and a small escaping/slot runtime (`ui/view.js`) with `data-i18n` stable-key markers.
- Shared layout templates used by authenticated and public shells, plus component templates for badges, chips, link chips, alerts, empty states, info rows, stat cards, section/table cards, skeletons, filter bars and row-action wrappers.
- Semantic design tokens and component/plugin CSS split (`tokens.css`, `app.css`, `components.css`, `plugins.css`).
- Decoration descriptors and metadata-first domain decorators; all page-local `*Badge` helpers and `*_TONE(S)` maps gone from `pages/*.js`.
- Raw API value cleanup: KPI `metricFormats`/raw numbers/CSV units from metadata, raw change-template schedule fields, raw follow-up dates, raw PRINCE2 tolerance values/units without prose `message`, raw project-insight projection/target/cost values without server `message`/`note`/`fallbackNote`; email outbox raw status/kind codes without display labels/colors.
- Key-based browser i18n runtime/catalogs/selector/checker (7,054 keys × en/de/ru), plural helper, reactive locale re-render, FormRenderer message-key support, all 55 form descriptors using inline localized `{en,de,ru}` blocks for titles/labels/help/placeholders; dropdown data-value labels and technical literals stay plain strings, data-management metadata left literal (no metadata label keys), Russian navigation/page ITIL terms localized to Cyrillic while German keeps common English terms, Sale Sail status/source/action codes and all 64 page modules plus shared UI/widget modules, visual editor keys, master-admin Translations editor (`#/admin/i18n`) covering UI catalogs and form localized blocks plus structural/placeholder validation.
- Standard list-screen helper + static descriptors; notifications/email log and Support queues migrated (server-side and client-side table modes).
- Unified `Intl` number/money/unit/short-date/hours/clock/SLA-target/humanize helpers and shared `normalizePagedRows`; project widgets and Sale Sail delegate to them; duplicated table loading skeletons use `renderTableSkeleton`.
- Shared SLA state decorator; superseded legacy `.tt-badge-neutral/muted` and unused `.tt-page*`/`.tt-plugin-page` CSS removed.
- Shared filter-bar component migrated on all 14 list pages; link stat cards migrated for Sale Sail; all raw page empty states migrated to `renderEmptyState` (49 calls); all page loading skeletons migrated to `renderTableSkeleton`/`renderLoadingCard`; all visible alerts use `renderAlert`; all raw page `tt-chip` spans migrated to `renderChip`/`renderLinkChip` with rich content/data-attribute/anchor slots (0 raw spans remain); all raw card heads migrated to `renderCardHead`; large-page widgets split out for ticket detail, Work Plaza, platform administration and Sale Sail helpers/modals; common table cells migrated to `cell` descriptors; timeline event titles localized from `events.<type>` keys and common sentences compose from structured event `meta`.
- Raw API presentation pass complete: all legacy `*Label`/`*Color`/`*Icon` response fields and composite CI/catalogue labels removed across transformers, services, portal APIs and admin/plugin projections; browser metadata/decorators are the sole presentation mapping; `bin/migrate-remove-api-label-fields` rewrites stored approval/CI-snapshot labels offline; `docs/api-contract.md` records raw-value rules and the removal/migration policy.
- API error envelopes localize known stable codes in the browser (`i18n/errors.js`), and common field validation rules include structured `fieldErrors` codes/params localized by `HttpClient`; common ticket/change timeline sentences compose from structured event `meta` + metadata with server prose as archive fallback; project forecast config `note` removed from API responses.
- `npm run test:all`: 159 PHP tests, 172 DOM tests, `bin/i18n-check.mjs` (7,054 keys × en/de/ru, 6,138 referenced keys + form/config metadata descriptor keys).

## A. Leftover legacy code and structures

### Page rendering
- 61 of 63 page modules still assemble page-specific HTML in JS template literals (notifications and support queues use descriptors; detail/form controllers are used by problem/change/release detail and incident/change create pages). Standard detail/form controllers and client-list mode exist; broader CRUD page migration remains incremental.
- 142 `formatter:` callbacks remain across 22 pages. Most are composite row cards/stacked cells/action buttons, but some are plain dates, links, booleans or badges that should be `cell` descriptors or named cell components.
- No page-type templates for custom dashboard/board/editor/portal pages beyond the shared page layout; page-level repeated structures are still inline:
  - filter bars: 0 raw (14 migrated to `renderFilterBar`)
  - raw `tt-empty` blocks: 0 raw (49 `renderEmptyState` calls)
  - raw `tt-skeleton` loading blocks: 0 raw pages (9 `renderTableSkeleton` calls + loading cards)
  - raw `tt-chip` spans: 0 (migrated to `renderChip`/`renderLinkChip` with rich content/data-attribute/anchor slots)
  - Bootstrap alerts: 18 hidden JS error containers remain raw across 12 pages; all visible notices use `renderAlert`
  - raw `tt-card-head`/`tt-card-title` pairs: 0 (all migrated to `renderCardHead`)
  - table `formatter:` callbacks: 142 across 22 pages (common mono/muted/textMain/booleanBadge/chip/codePill/mainSub/text cells migrated to declarative `cell` renderers)
- Shell chrome/sidebar/topbar remain JS template literals; only the page header/body and public layout shells use templates. Plugin sidebars are still string builders.
- Large pages have been split into feature/widget modules: `sale-sail.js` 1,320 lines (with widgets/cold-calling/lead modules), `drawer-page.js` 537 (manifest helpers extracted), `drawer-common.js` 360 + `drawer-modals.js` 359 + `drawer-utils.js`, plus earlier ticket-detail/Work Plaza/platform admin widgets. Remaining large page is mainly the Sale Sail route shell.

### i18n
- 7,054 keys cover shell chrome/navigation/theme/locale labels, static decorator labels, mapped core ITSM metadata descriptors, stable-ID project/ceremony and Sale Sail checklist catalog copy, Sale Sail source/action/status/offer-type codes, timeline event titles/sentences, API error codes and common validation field codes, the visual request-form editor, all 55 form descriptors using embedded localized blocks, all 64 page modules (dashboard/CMDB/services/requests/customers/DCIM/changes/releases/projects/PRINCE2/Doc Drawer/Work Plaza/Sale Sail/privacy/mail/platform/admin/reports/feedback and core service-desk pages) and shared UI/widget modules. All meaningful form metadata has `de`/`ru` translations; remaining same-as-English values are technical identifiers, sample data or legitimate cognates. Server-generated API prose, outbound email templates, uncommon server validation prose, a few unmapped decorator fallback labels and unknown/legacy timeline/email message prose are still outside the browser catalogs.
- `FormRenderer`, `modal.js` and `ui/i18n-text.js` resolve localized form blocks (`{en,de,ru}`) with English fallback; metadata/technical/user data stays literal. The locale selector re-renders the current route reactively without a full reload.
- `bin/i18n-check.mjs` validates static references, form localized blocks (complete locales + placeholder parity), rejects translation pointer keys in forms and metadata label keys in config, checks dynamic visual-editor field-type keys, catalog/placeholder parity and mapped metadata status descriptor keys; dynamic key construction in decorators/pages remains a candidate for stronger checks.

### API contract
- Legacy presentation fields are removed from API responses: stable IDs/codes and raw values are the contract; browser metadata/decorators resolve labels/tones/icons; `ViewService` rows, outbox/project/portal/admin projections and CMDB reference options no longer ship display labels. Stored legacy approval labels and CI snapshot labels are migrated offline by `bin/migrate-remove-api-label-fields`.
- Known API error codes localize client-side; common timeline status/change/assignment/resolution events compose from structured `meta` + metadata with server messages as archive fallback; project forecast config `note` was removed from API output.
- Remaining server-language prose: less common field-level validation messages outside the structured describer rules, unknown/legacy timeline and email templates, and some insight/summary fallback text.

### CSS
- Legacy `.tt-badge-neutral`/`.tt-badge-muted` and `.tt-plugin-page` rules are gone; `.tt-page-head/title/subtitle/actions` remain active shell styles. `.tt-sla-info` and `.tt-cal-freeze` are dynamic tone/event classes and remain intentionally.
- Pages still mix Bootstrap utility/colour classes (`bg-*`, `text-*`, `text-bg-*`, `--bs-*`) with semantic tokens; 13 inline styles remain for dynamic progress/rack/roadmap geometry, grid row placement, dynamic colour variables and a colour swatch. Static pre-wrap/max-width/border/icon-size/chart-marker styles moved to component CSS utilities.

## B. Near-duplicate elements and unification/simplification candidates

| Candidate | Current duplication | Proposed simplification |
| --- | --- | --- |
| Local helper functions across pages | 25 duplicated function names; examples: `formatClock` (ceremonies/standup), `formatTarget` (ticket-detail/ticket-new), `label`/`text` (operations/services), `sourceLabel` (improvement/sale-sail), `humanizeKey` (report-kpis/work-plaza), `normalizePage` (changes/problems/releases), `cardHtml` (feedback/unsubscribe), `renderTable`/`load`/`openEdit`/`openCreate` patterns | Move pure formatting/domain helpers to `ui/formatters.js` or domain modules; share page-controller primitives. |
| Empty states | Resolved: all page empty states use `renderEmptyState`; legacy `ticket-widgets.emptyState`/`project-widgets.emptyBlock` remain as thin wrappers for plugin widgets. | Keep one component; fold wrapper exports if they grow. |
| Alerts/notices | Resolved for visible notices: all use `renderAlert`; 18 hidden JS error containers remain raw for targeted error injection. | Convert hidden error containers to shared error slots/components during controller rollout. |
| Filter bars | Resolved: all 14 list-page filter bars use `renderFilterBar`; filter controls remain page-specific option lists. | Optionally add declarative filter-control descriptors where repeated. |
| Skeletons/loading | Resolved for page loading: `renderTableSkeleton`, `renderLoadingCard`, `renderSkeletonLines`; a few hidden/bootstrapping states remain inline. | Reuse loading components in controller rollout. |
| Cards/headers | Resolved: all raw card heads use `renderCardHead`; local stat/card helpers remain in sale-sail/public pages. | Keep custom cards where layout is intentionally bespoke. |
| Badge/chip raw markup | Resolved for chips: all page chips use `renderChip`/`renderLinkChip`/decorators. `badge()` remains widely used for ad-hoc contextual flags. | Keep chips in shared components/decorators; optionally migrate repeated badge conditionals to named decorators. |
| Status/flag conditionals still in pages | SLA state badges in ticket/change/service-requests, Work Plaza active/feedback/approval badges, project ceremony record status, reports health status, dashboard SLA marker, Doc Drawer signature/manifest flags, PRINCE2 principles/roles | Create small domain decorators for SLA state, approval/boolean/verification flags and shared marker/status components. |
| Pricing formatting | Resolved for catalogue/Work Plaza: shared `ui/pricing.js` (`formatPricingLine`, `formatItemPricing`, `pricingLinesForItem`); Sale Sail still has local money helper for code-prefixed amounts. | Use shared pricing helpers for any remaining catalog/product displays and keep money formatting in `formatters.js`. |
| Date/time formatting | Mostly unified: project-ceremony-records/privacy use `ui/formatters` UTC helpers; attachments use `core/dom.formatDateTime`; sale-sail `safeDate` remains a thin timezone/date-only wrapper. | Move remaining wrapper helpers into `ui/formatters.js` if they grow; keep one shared date/duration implementation. |
| Error/public cards | `page-error.js` error cards, feedback/unsubscribe local `cardHtml`, drawer-common modal/error helpers still have local layout variants. | Shared `renderMessageCard`/`renderErrorCard` component with icon/tone/title/body/action slots. |
| Table formatters | 142 `formatter:` callbacks across 22 pages; repeated "stacked title + link + badges + sub" and "row actions" shapes; common mono/muted/textMain/booleanBadge/chip/codePill/mainSub/text cells use `cell` descriptors. | Build shared `ui/cells/` components (row link stack, stacked metadata, action buttons) and descriptor names; keep `formatter` only for truly one-off cells. |
| Page shell/controller boilerplate | `ui/detail-screen.js` and `ui/form-screen.js` now standardize detail/form loading/error/mounting (used by problem/change/release details and incident/change create pages); standard CRUD/list pages still repeat shell/table boilerplate. | Extend descriptors/controllers to more standard CRUD pages and add filter-query descriptors where useful. |
| Server display labels vs client decorators | Resolved: API returns stable IDs/raw values; metadata carries base definitions and client decorators own presentation mapping. Remaining duplication is only within metadata/decorator fallback catalogs. | Keep metadata as the single label/icon source; use local decorator fallback catalogs only for controlled codes absent from metadata. |
| CSS tone classes vs Bootstrap utilities | Semantic `.tt-badge--*`/`.tt-chip--*` plus inline `--bs-*`/colour utility usage and 13 dynamic inline styles | Finish token-only components; move remaining dynamic colour/geometry styles to component variants where practical. |
| Layout CSS leftovers | Resolved: superseded `.tt-badge-neutral/muted`, `.tt-plugin-page` and unused scaffold classes removed; active shell/template primitives remain. | Keep the audit check in the periodic assessment. |

## Recommended next sequence

1. **Server prose and remaining dynamic keys**: extend validation field rules for less common server messages, localize outbound email templates where appropriate, add fallback keys for unmapped decorator codes and strengthen dynamic-key checks for decorators.
2. **Continue controller/primitives rollout**: migrate remaining standard CRUD/list pages to `list-screen`/descriptors or `detail-screen`/`form-screen`; migrate composite table cells into shared `ui/cells` components; convert hidden JS error containers to shared slots.
4. **Split remaining large workspaces**: break up the remaining `sale-sail.js` route renderers into feature modules.
5. **Re-run assessment**: track remaining metrics after the controller/card rollout.
