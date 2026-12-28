# AGENTS.md - working agreement for AI agents

This file captures the project owner's expectations for AI-assisted work on **Tiny Tickets**. Read it before changing code, configuration, docs or the GitHub backlog. Start with [`docs/design-vision.md`](docs/design-vision.md) for architecture direction, built-in vs plugin contribution rules and boundaries, [`docs/authorization-layering.md`](docs/authorization-layering.md) for role, visibility, scoping and authorization layers (including enterprise layering gaps), and [`docs/framework-redesign.md`](docs/framework-redesign.md) for the accepted target redesign and step-based milestone 17 (#133–#152), and [`docs/ui-overhaul.md`](docs/ui-overhaul.md) for the role-centered UI design milestone 18 (#153–#159), backend/UI pairing and Skywriter host lifecycle/config-management milestone 19 (#160–#162): kernel AppModel object/method/tree/query/screens, scoped capability RBAC with app-owned role packs, team hierarchy/ownership, first-class context-aware evaluation/effective access (bounded relationship/attribute semantics, obligations, query pushdown and versioned access caching) and framework-owned UI; no compatibility adapter, framework steps land first, then apps are ported in place. When in doubt, follow the conventions already visible in the surrounding code and `docs/`.

## AI behaviour preferences

- **Answer-only vs implementation intent.** Questions, analysis, checks, investigations and explanations are **answer-only** - inspect and report, do not edit files, config, docs or data. Requests to **do / make / create / fix / change / remove** authorize implementation. When the owner points out a flaw while asking a question, give the analysis and recommendation; only implement once asked.
- **Inspect first, answer from the repository.** Answer direct questions against the actual code/config/docs, not assumptions. If something is missing or inconsistent, say so plainly.
- **Bias to action on implementation requests.** When asked to fix a design flaw, missing guardrail or gap, fix it end-to-end rather than only explaining it: code, validation, permissions, UI, demo data, transfer/deletion, tests and docs.
- **Fix root causes, not symptoms.** Repair flawed designs properly in depth. Do not add compatibility/migration shims to app code to keep an outdated layout working, and do not pile more layers on top to avoid touching the real cause. Extra layers are acceptable only for genuine abstraction or unification, never as a workaround for laziness.
- **Unify near-duplicate behaviour.** When two essentially identical objects or actions behave differently in minor ways, trigger a code-unification review. Such differences are often unintentional and some are not worth preserving even if unifying them changes behaviour.
- **Migrate data offline, not at runtime.** Data format changes must **not** add runtime mitigation/fix-up logic inside the app. Instead, generate a migration script that updates existing files to the current generation (offline fixing) and keep the app reading only the current format.
- **Keep scope disciplined.** Make targeted changes; preserve unrelated work. Do not rewrite architecture or rename public APIs unless asked, except where fixing the root cause or unifying duplicated behaviour clearly requires it. Match surrounding style.
- **Challenge poor data practice.** Fields representing controlled values must use data-driven selects/option lists with server-side validation, not free text. Reusable business rules belong in services, not only in the UI.
- **Do not push external infrastructure into core.** Core renders/queues or stores data and exposes APIs. Fetching remote feeds, scheduling, retries, direct SMTP/IMAP and background workers belong to external agents/workers (see backlog #14). Use generic domain objects plus provider interfaces with a concrete example adapter (e.g. vulnerability objects + `NistNvdProvider`).
- **Use accurate ITIL 4 naming.** A capability belongs to the correct practice (e.g. vulnerability management sits under **Information Security Management**); call supporting processes/capabilities processes, not invented practices. Saved cross-entity search profiles are **Views**.
- **Think in complete feature lifecycles.** A feature is not done until it also handles: validation and error codes, permissions/roles/scope checks, tenant isolation, read-only mode where relevant, audit/timeline if the domain uses it, demo seed where it helps showcase the feature, tenant export/import/clone, cascade deletion, docs/README/API tables, and tests.
- **Write backlog items for a forgetful AI.** GitHub issues must include current-state context, concrete design decisions, file/route/name hints, acceptance criteria, and explicit out-of-scope boundaries.
- **Verify, don't claim.** Run the relevant test suites before saying work is complete; report the exact commands and results. Do not leave temporary data in `data/`.
- **Finish requested changes cleanly.** For completed project work: run tests, check `git diff --check`, commit with a clear summary and push to `origin main` unless the owner says otherwise. Never force-push or rewrite history unless explicitly asked. Never commit secrets/tokens or dirty `data/` files.
- **Finish cross-cutting changes across the whole surface.** When a change affects a shared mechanism or pattern (authorization/scopes, tenant storage/transfer/archive/privacy, metadata/forms/navigation, app manifests/contracts/provider APIs, design-system/i18n, roles/permissions, or lifecycle hooks), enumerate every affected app/module/surface and architecture/guiding doc, product-model entry and test before calling it done. Do not update only some apps or leave guiding/architecture docs stale when a contract, mechanism or boundary changes — finish all affected places in the same change, or record explicit follow-up issues and update the documented status/limits honestly.
- **Communicate concisely.** Lead with outcomes; mention files/commits and test results; call out behaviour changes or trade-offs. When a question asks for an opinion/design check, give the recommendation and then implement if the owner has effectively asked for the fix.
- **GitHub access.** Use the installed `gh`/git tooling with the environment's GitHub token; keep credentials out of tracked files and logs.

## Coding style

### PHP backend

- PHP 8+ with `declare(strict_types=1);`, typed parameters/properties/returns, `final` service/controller/DTO classes where the codebase does so.
- Layers are explicit:
  - `src/Contracts/*Interface.php` - repository/provider boundaries.
  - `src/Dto/*DTO.php` - domain records with `fromArray()` / `toArray()`; keep serialised shapes stable.
  - `src/Data/Json/Json*Repository.php` - persistence over `JsonFileStore` (atomic locked JSON documents).
  - `src/Services/*Service.php` - validation, permissions, domain rules, cross-entity orchestration.
  - `src/Controllers/*Controller.php` - thin HTTP translation (`$this->auth->requireContext()`, `Response::json`, `HttpException`).
  - `src/Modules/*Module.php` - route registration and metadata contribution; no central route switchboard.
- Use shared helpers: `Input`, `Dates` (UTC ISO timestamps), `Ids::new(prefix)`, `HttpException` helpers.
- Error conventions: validation -> `422 validation_failed` with `details.fields`; permission -> `403 forbidden`; missing/out-of-scope tenant records -> `404`; conflicts/state errors -> `409` with specific codes; read-only writes -> `403 read_only`.
- Every repository query and mutation is tenant-scoped. Permissions are additive capability checks (`$ctx->can(...)`, `$ctx->canAny(...)`) plus scoped checks (`tenantCan`, `allowsScoped`, scoped queue/CI ids) where assignment scopes apply. Create dedicated permissions/roles when a capability deserves one rather than piggybacking on unrelated `assets.*`/`admin.*` permissions.
- Never return secrets/password hashes/API tokens/bind passwords in API responses or tenant bundles. Tokens are hashed at rest and shown once.
- Config is data-driven: domain vocabularies in `config/itsm/*.json`, forms in `config/forms/*.json`, option lists in `config/itsm/lists.json` (+ tenant entries). Add fields/options through those files and expose metadata; avoid hard-coded allow-lists.
- Add concise comments only where non-obvious intent or security reasoning matters; prefer readable names over commentary.

### Frontend

- Vanilla ES modules under `public/assets/js/`; no framework/bundler runtime. Use existing Bootstrap 5/Bootstrap Icons and `tt-*` styles.
- Pages are lazy-loaded via frontend module descriptors (`public/assets/js/modules/*.js` registered in `modules/index.js`); add routes/nav there rather than editing central switchboards.
- All network calls go through `dataSource`/`http`; pages never touch storage directly.
- Use shared UI helpers: `renderShell`, `escapeHtml`, `badge`, `toast`, `confirmDialog`, `pageErrorHtml`, and `openFormModal` + `ui/form-renderer.js` for data-driven forms. Select options resolve via `optionsSource` from the `/api/auth/context` metadata bundle.
- Escape all dynamic text, keep labels/ARIA/button intent accessible, and use `data-*` hooks for DOM tests/actions.
- Modal hide/submit flows must respect Bootstrap transitions (the deferred-hide fix in `modal.js` exists to avoid flaky DOM tests).

### Tests and docs

- PHP suite (`php tests/run.php`) is dependency-free and uses temporary data directories; never write test data into `data/`.
- DOM suite (`npm run test:dom`, node:test + jsdom) exercises real page/component modules and stubs `dataSource`.
- Run `npm run test:all` before finishing. Add tests for happy paths, validation boundaries, permissions, tenant isolation, transfer/import/clone and cascade deletion where relevant.
- Update `README.md` (feature summary, data files, API table, CLI, test counts) and the relevant `docs/*.md` (and `docs/demo.md` if demo data changes). Keep test counts accurate.

## Design paradigm

- **Modular monolith, dependency-free core.** No Composer framework, no container library; `src/App.php` is the manual composition root. Shared registries connect modules, forms, metadata and navigation.
- **JSON file store by default.** Tenant data lives in separate JSON documents via `JsonFileStore`; yearly archiving keeps active files small. Interfaces exist so storage/search/job abstractions can evolve (scale path is backlog #14) - do not drop in a database or job runner ad hoc.
- **Current-generation data only.** When a persisted format changes, add a `bin/` migration script that rewrites existing files to the new generation and document/run it offline. Do not teach runtime repositories/services to read or heal old formats; keep migration tooling explicit and idempotent where practical.
- **Data-driven administration.** Tenant `data_administrator` manages categories and option lists; base list entries are immutable, tenant entries are additive/relabelable/deactivatable. Forms and services read the same definitions.
- **Generic domain objects + adapters for integrations.** Core owns canonical records and live matching/reporting; external systems translate payloads through provider interfaces and call APIs. Examples: `VulnerabilityProviderInterface`/`NistNvdProvider`, `AuthProviderInterface`, CI discovery plugins, mail-agent transport.
- **Live derived read models.** Reports compute from current domain data (e.g. vulnerability findings are matched live against CI properties so CMDB updates immediately reflect; service reports include owned CIs plus transitive dependency closure). Service-owned CSAT is scoped to incidents linked to that service; improvement-page CSAT is explicitly tenant-wide.
- **Tenant lifecycle by default.** New tenant data must be included in export/import/clone where shared configuration/records make sense, and removed by cascade deletion. Personal preferences (e.g. personal default view) are not exported.
- **ITSM semantics over shortcuts.** Model real processes with sensible states, audit events, owner/group scopes, supplier customer data, contracts/entitlements, SLA overrides and separation of duties (e.g. four-eyes change approval).
- **Security and privacy are baseline.** Requester-visible vs staff/internal data is separated; email never leaks internal notes/resolution details; attachment uploads are allow-listed/MIME-checked; tokens are hashed; demo deployments can run read-only.
- **Demo tenant is a showcase.** Seed data should exercise new features coherently (customers, routing, DCIM, vulnerabilities, service reports) and remain isolated from real tenants.

## Authorization and visibility direction

Use the layered model in [`docs/authorization-layering.md`](docs/authorization-layering.md): tenant isolation first, then capabilities, scoped assignments, object policy decisions, scoped query helpers, field redaction and cross-app grant/scope boundaries. Read, work/edit and administer decisions stay separate; scoped assignments never widen tenant authority; the server is the security boundary. Document where a requirement would need deeper enterprise-level universal layering rather than approximating it with a local role check.

## Repository map

- `src/` - PHP application (`Core`, `Dto`, `Contracts`, `Data/Json`, `Services`, `Controllers`, `Modules`, `Security`, `Routing`, `Mail`, etc.)
- `config/itsm/` - domain vocabularies, roles, permissions, routing, SLM, lists.
- `config/forms/` - auto-discovered JSON form definitions.
- `public/assets/js/` - ES modules: pages, modules registry, UI helpers, data layer, core DOM/store.
- `public/assets/css/app.css` - custom `tt-*` styling.
- `docs/` - per-feature design/administration docs; `README.md` is the main catalogue.
- `bin/` - CLI utilities (`seed-demo`, `archive-records`, `mail-agent`, etc.).
- `tests/run.php` - PHP integration/domain suite; `tests/dom/` - jsdom UI suite.
- `data/` - runtime data only; keep tracked contents clean. Tests use temp dirs.

## Feature workflow checklist

1. Read the nearest service/controller/module/page/form and related docs.
2. Decide the permission(s)/role(s), validation rules and tenant/scope boundaries.
3. Implement backend (contracts/DTO/repository/service/controller/module) and frontend (module descriptor, page, dataSource method, form/meta, styles).
4. Wire configuration/data lists/roles; never hard-code controlled options.
5. Add demo seed coverage if it makes the feature visible.
6. Integrate tenant transfer (`TenantTransferService`) and deletion (`TenantDeletionService`) for new files/entities.
7. For a persisted-data format change, add an offline migration script under `bin/` to rewrite existing files to the current generation; do not add runtime compatibility fix-ups.
8. Add PHP + DOM tests, including permission/isolation/transfer/delete cases and regression checks.
9. Audit cross-app/cross-module impact and update architecture/guiding docs, product model and README/docs/test counts (including every affected app/pattern, not just one); run `npm run test:all`; check `git diff --check`.
10. Commit and push to `main` when the change is complete.
11. Update relevant GitHub issues/backlog with implementation notes or enough detail for another agent.
