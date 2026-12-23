# Module architecture: forms, rules and handlers as plug-in sub-systems

Tiny Tickets is organised as a set of **management sub-systems (modules)** on top of shared backends and registries. A module is not a monolith slice: it owns its own form files, rule/config fragment and handlers, and plugs into the application through shared registries instead of editing central switchboards.

## Design vision

Each management area - incidents, changes, problems, service requests, knowledge/KCS, CMDB/DCIM, categories, SLM/reporting and administration - is a self-contained module with three layers:

1. **Forms** - per-type JSON templates in `config/forms/<type>.json`. A module's layout, field validation hints, conditional visibility and option sources live together in its own file. Adding or customising a form is a data-only change.
2. **Rules** - data-driven ITSM definitions split by domain in `config/itsm/<domain>.json` (`incidents.json`, `changes.json`, `assets.json`, `problems.json`, `service_requests.json`, `knowledge.json`, `slm.json`, `roles.json`, `permissions.json`, ...). `ItsmConfig` merges the fragments at startup and rejects duplicate top-level keys, so each definition has one unambiguous owner and editing one domain never means editing a huge shared file.
3. **Handlers** - the module's repository contract, JSON backend, domain service and controller remain separate files with clear responsibilities. Shared cross-cutting backends (tenant-scoped JSON store, sequences, auth/permissions, categories, notifications) are injected rather than re-implemented.

## Product model

Product-level responsibilities, components/contracts, role/view fit, gaps and design decisions live in the machine-readable [`product/application-model.json`](product/application-model.json); see [`product/design-guide.md`](product/design-guide.md) and `bin/product-model`. Use that model for role/product context and this document for module architecture.

## Shared registries

### Backend

- `src/Modules/ModuleInterface.php` defines a module: `id()`, `registerRoutes(Router, App)` and `contributeMeta(ctx, meta, App)`. Modules/plugins that own tenant-editable option lists or data-admin resources also implement `src/Contracts/DataAdminContributorInterface.php` (`contributeDataAdmin(App)`); `App` registers their descriptors into `DataAdminRegistry` with app-plugin gating, and core `DataAdminModule` exposes them through the shared catalog, generic `/api/lists` CRUD, maker-checker staging/audit and Data management UI.
- `src/Modules/ModuleRegistry.php` is the backend registry. `App` registers modules once; the registry registers all module routes on the shared `Router` and folds module metadata contributions into the `/api/auth/context` bundle. Duplicate module IDs are rejected. Modules/apps contributing object authorization policies implement `src/Contracts/AuthorizationPolicyContributorInterface.php`; `App` registers their descriptors into `AuthorizationPolicyRegistry` automatically, and `AuthorizationService` exposes decisions plus the versioned security catalog under `/api/auth/context` (`access`) and `/api/auth/access` (see [`roles-and-directory.md`](roles-and-directory.md)).
- Modules live in `src/Modules/*Module.php` (`CoreModule`, `IncidentModule`, `ChangeModule`, `ProblemModule`, `ServiceRequestModule`, `KnowledgeModule`, `SlaModule`, `AdminModule`, `AssetModule`, `CategoryModule`). `App.php` remains the composition root for shared backends; it no longer contains a giant route table or controller list.
- `src/Forms/FormRegistry.php` auto-discovers `config/forms/*.json`. `MetaController` asks the registry; there is no hardcoded `FORMS` allow-list. Dropping in a new `<name>.json` makes `GET /api/meta/forms/<name>` work immediately (the setup form retains its pre-installation access rule).
- `src/Support/ItsmConfig.php` supports `fromDirectory()` (preferred, `config/itsm/`) and the legacy monolithic `fromFile()` for compatibility.
- Metadata option lists are module contributions: `AssetModule` derives room/rack/network/switch options from the shared CI list; `CategoryModule` merges tenant custom categories/option lists with the immutable base catalogue and publishes per-object category/list options (`DataListService`). `CategoryModule` also contributes Tiny Tickets' option lists and `categories` resource to the shared `DataAdminRegistry`; `SlaModule`, `CustomerModule`, `RoutingRuleModule`, `SupportQueueModule`, `ServiceCatalogModule`, `AdminModule` and `DataAdminModule` contribute their own data-admin resources/actions. `GovernanceModule` contributes its controlled vocabularies (subject/template/control/recurrence/clock/anchor/stage/evidence/follow-up lists as tenant-editable option lists; question types and schedule intervals read-only because their ids are code-backed) and consumes active list values in its metadata and validation. Other built-ins/plugins contribute to the same registry instead of editing core Data management.

### Frontend

#### Frontend authorization contract

`public/assets/js/core/authorization.js` is the single frontend authorization/visibility helper. `store.applyContext()` stores the versioned JSON security catalog (`access`) from `/api/auth/context` on `store.state.access`; `dataSource.getAccessCatalog()` also reads `GET /api/auth/access` when needed.

- Capability checks use `hasCapability(permission)`, `hasAnyCapability(...)` and `hasAllCapabilities(...)` (catalog actor permissions are authoritative, with `store.state.permissions` as fallback). Existing `store.can()` delegates to the same effective permission list.
- Object decisions use `canOperation(objectType, operation, object?, options?)`, `operationAccess(...)` and `canAnyOperation(...)`. The preferred server response shape is a standard boolean operation map, for example `"access": {"read": true, "update": false, "delete": false}` (nested `operations`/`decisions` maps and `{allowed, reason}` values are also accepted). The helper reads that map without inventing role or ACL logic. A legacy object `permissions` map (`canEdit`, `canDelete`, etc.) is read only as a temporary migration fallback while app tasks migrate. Object-gated actions deny by default when the operation or metadata is missing.
- Visibility uses `isVisible(object)` and `visibleObjects(list)`: explicit `access.read`/`access.view` decisions control visibility, `hidden: true`/`visible: false` always hide, and missing metadata denies unless a caller explicitly opts into `allowUnannotated`. Pages must not render inaccessible object data.
- `routeDecision(route, options)` / `canAccessRoute(...)` evaluate app/plugin enablement first (`disabled`) and then coarse any-of/all-of capabilities (`forbidden`); the router guard uses this for UX and renders the existing contextual 403 page. `canSeeNavItem(item)` applies app enablement, `permission`, `anyPermission` and `ownerOnly` rules for sidebar entries.
- The server remains the security boundary. Frontend helpers only hide/disable controls and avoid rendering inaccessible data; editing local JS state cannot grant API access. App pages migrate to standard `access` maps and remove page-local role/permission fallbacks; representative consumers include Work item detail and the migrated Tiny Tickets incident detail/major-incident widgets, service-request detail actions, shared workflow panel, change detail, release detail, asset/config register, DCIM rack controls, knowledge detail actions, problem detail actions, customer/contract actions, improvement register, saved-view controls, Doc Drawer space/page/file/comment/manifest controls, Scope Crepe project/work-item/sprint/standup/ceremony/PRINCE2 controls and project access modal and attachment delete controls (`WorkItemService`, `TicketService`, `MajorIncidentService`, `ServiceRequestService`, `TaskService`, `ApprovalService`, `ChangeService`, `ReleaseService`, `AssetService`/`AssetTransformer`, `KnowledgeService`, `ProblemService`, `CustomerService`, `ImprovementActionService`/`PirService`/`FeedbackService`, `ViewService`, `ServiceProfileService` and `ReportingService` emit `access` alongside legacy `permissions` or capability fallback during migration).

- `public/assets/js/modules/*.js` are frontend module descriptors. Each exports `id`, lazy `routes` (`load` + `exportName` + optional `permissions`) and `nav` entries (section, order, item).
- `public/assets/js/modules/index.js` is the frontend module registry.
- `public/assets/js/app.js` consumes the registry to register guarded routes and lazily import page chunks; it only hard-codes the public bootstrap routes (`/`, `/setup`, `/login`, `/unsubscribe`).
- `public/assets/js/config/navigation.js` builds sidebar sections from the same registry instead of maintaining a second hard-coded list.
- Forms are rendered by one shared `ui/form-renderer.js`; pages only orchestrate data loading and actions through the shared `dataSource`.

## Adding or customising something

- **New form or form edit:** add/edit `config/forms/<name>.json`. No PHP/JS switchboard edit is required to serve it.
- **New domain value / category / SLA target / CI type:** edit the owning `config/itsm/<domain>.json` fragment.
- **New page in an existing module:** add the page under `public/assets/js/pages/` and add a route (and optional nav entry) to that module's descriptor.
- **New backend endpoint in an existing module:** add the controller method and register the route in the module's `registerRoutes()`.
- **New object authorization policy:** implement `AuthorizationPolicyContributorInterface::authorizationPolicy()` on the owning module and return object types/operations/role grants/hooks; the shared registry validates it at startup and includes it in the security catalog. No core authorization code edit is required.
- **New management module:** add a `ModuleInterface` implementation in `src/Modules/`, register it in `App`'s module registry, add a frontend descriptor to `public/assets/js/modules/index.js`, and add its form/config fragments. Shared auth, tenant scoping, store and metadata pipeline are reused automatically. If it owns editable option lists/taxonomies or maker-checker data-admin collections, implement `DataAdminContributorInterface` and declare the lists/resources/actions/permissions there; no core Data management code changes are needed.
- **New tenant-editable vocabulary/list:** implement `contributeDataAdmin()` with an `optionLists` entry (base entries + actions + fields + permissions) and consume it through `DataListService::optionsFor()`; it automatically appears in the core Option lists UI/API and metadata. For a bespoke admin collection, register a `resources` descriptor with action endpoints and approval/audit mode so maker-checker staging, audit summaries and catalog metadata apply automatically.

## Shared backends and boundaries

- **Persistence:** each module has a repository contract in `src/Contracts/` and a JSON implementation in `src/Data/Json/` sharing `JsonFileStore`. Generation-2 JSON isolates tenants under `data/tenants/<tenantId>/`; `StorageCapabilitiesDTO` exposes backend limits and `tests/storage_contract.php` is the shared repository contract harness. Swapping the backend means implementing the contract, not rewriting handlers/UI. See [`storage.md`](storage.md).
- **Tenancy, auth and permissions:** all requests go through `AuthService`/`AuthContextDTO`; modules call `$ctx->can(...)` and scope queries by `$ctx->tenant->id`.
- **Object authorization and grants:** policy contributors declare object/operation semantics through `AuthorizationPolicyContributorInterface`; the shared `AuthorizationPolicyRegistry`/`AuthorizationService` produce decisions and the security catalog, while `AccessGrantService` (`access_grants.json`) stores reusable additive ACL grants with domain validators/gates and principal matching helpers. Apps migrate from bespoke ACL stores to this layer using offline `bin/` migrations and the `accessGrants` tenant-transfer section.
- **Sequence numbering:** per-tenant counters are exposed through `SequenceRepositoryInterface`, with prefixes configured per module in `config/itsm/app.json`.
- **Metadata:** `/api/auth/context` is assembled once by `MetaService` and enriched by module contributors; forms declare their option sources by metadata key.
- **Frontend transport:** all modules use `dataSource`/`http` and shared DOM/shell helpers; no page talks to storage directly.

## Honest boundaries

- Lifecycle transition enforcement still lives in each module's service handler (for example `ChangeService::approve()` or `ProblemService::transition()`), reading status vocabularies from that module's config fragment. Making every transition declarative is a possible next step, but the rules are isolated per module rather than centralised.
- Existing services are still instantiated in the `App` composition root and passed into module handlers; the route/meta/form/nav registries are shared, while dependency injection remains manual (no container library, keeping the project dependency-free).
- The reporting service reads across asset, incident, change, problem, service-request and knowledge repositories; it is exposed by the SLM module as a read-model rather than owning those stores.
