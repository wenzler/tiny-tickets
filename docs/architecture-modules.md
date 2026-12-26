# Module architecture: forms, rules and handlers as plug-in sub-systems

Tiny Tickets is organised as a set of **management sub-systems (modules)** on top of shared backends and registries. A module is not a monolith slice: it owns its own form files, rule/config fragment and handlers, and plugs into the application through shared registries instead of editing central switchboards.

## Design vision

For the high-level architecture direction, built-in vs plugin/app contributor guide and enterprise boundaries, start with [`design-vision.md`](design-vision.md) and [`authorization-layering.md`](authorization-layering.md). This document covers the module/registry mechanics.

Each management area - incidents, changes, problems, service requests, knowledge/KCS, CMDB/DCIM, categories, SLM/reporting and administration - is a self-contained module with three layers:

1. **Forms** - per-type JSON templates in `config/forms/<type>.json`. A module's layout, field validation hints, conditional visibility and option sources live together in its own file. Adding or customising a form is a data-only change.
2. **Rules** - data-driven ITSM definitions split by domain in `config/itsm/<domain>.json` (`incidents.json`, `changes.json`, `assets.json`, `problems.json`, `service_requests.json`, `knowledge.json`, `slm.json`, `roles.json`, `permissions.json`, ...). `ItsmConfig` merges the fragments at startup and rejects duplicate top-level keys, so each definition has one unambiguous owner and editing one domain never means editing a huge shared file.
3. **Handlers** - the module's repository contract, JSON backend, domain service and controller remain separate files with clear responsibilities. Shared cross-cutting backends (tenant-scoped JSON store, sequences, auth/permissions, categories, notifications) are injected rather than re-implemented.

## Product model

Product-level responsibilities, components/contracts, role/view fit, gaps and design decisions live in the machine-readable [`product/application-model.json`](product/application-model.json); see [`product/design-guide.md`](product/design-guide.md) and `bin/product-model`. Use that model for role/product context and this document for module architecture.

## Shared registries

### Backend

- `src/Modules/ModuleInterface.php` defines a module: `id()`, `registerRoutes(Router, App)` and `contributeMeta(ctx, meta, App)`. Modules/plugins that own tenant-editable option lists or data-admin resources also implement `src/Contracts/DataAdminContributorInterface.php` (`contributeDataAdmin(App)`); `App` registers their descriptors into `DataAdminRegistry` with app-plugin gating, and core `DataAdminModule` exposes them through the shared catalog, generic `/api/lists` CRUD, maker-checker staging/audit and Data management UI.
- `src/Apps/AppRuntimeRegistry.php` + `src/Contracts/AppRuntimeProviderInterface.php` are the runtime ownership registry: built-in app providers own repository/service composition, declarative document descriptors (`documents()`/`AppDocumentDefinition`) that derive storage collection/file routing, SQL schema metadata, deletion/layout migration lists and archive ownership, tenant transfer sections/handlers and archive/privacy/governance contributions (see [`platform-shell.md`](platform-shell.md) and [`storage.md`](storage.md)). `TenantStorageRouter`, `SqlCollectionCatalog`, `JsonLayoutMigrationService`, `TenantDeletionService` and `TenantTransferService` orchestrate registered providers instead of per-app switchboards. Providers declare modules via `modules()` and lazy services via `serviceDefinitions()`; `AppServiceRegistry` validates dependencies/cycles at startup and resolves module/service composition from the manifest without editing an `App.php` module list.
- `src/Modules/ModuleRegistry.php` is the backend registry. `App` composes modules from registered runtime providers (manifest `runtimeProvider`), registers each module once, registers all module routes on the shared `Router` and folds module metadata contributions into the `/api/auth/context` bundle. Duplicate module IDs are rejected. Modules/apps contributing object authorization policies implement `src/Contracts/AuthorizationPolicyContributorInterface.php`; `App` registers their descriptors into `AuthorizationPolicyRegistry` automatically, and `AuthorizationService` exposes decisions plus the versioned security catalog under `/api/auth/context` (`access`) and `/api/auth/access` (see [`roles-and-directory.md`](roles-and-directory.md)).
- Modules live in `src/Modules/*Module.php` (`CoreModule`, `IncidentModule`, `ChangeModule`, `ProblemModule`, `ServiceRequestModule`, `KnowledgeModule`, `SlaModule`, `AdminModule`, `AssetModule`, `CategoryModule`). `App.php` remains the composition root for shared backends; it no longer contains a giant route table or controller list.
- `src/Forms/FormRegistry.php` auto-discovers `config/forms/*.json`. `MetaController` asks the registry; there is no hardcoded `FORMS` allow-list. Dropping in a new `<name>.json` makes `GET /api/meta/forms/<name>` work immediately (the setup form retains its pre-installation access rule).
- `src/Support/ItsmConfig.php` loads per-domain fragments from `config/itsm/` (`fromDirectory()`/`fromPath()`); monolithic `config/itsm.json` files are no longer read at runtime.
- Metadata option lists are module contributions: `AssetModule` derives room/rack/network/switch options from the shared CI list; `CategoryModule` merges tenant custom categories/option lists with the immutable base catalogue and publishes per-object category/list options (`DataListService`). `CategoryModule` also contributes Tiny Tickets' option lists and `categories` resource to the shared `DataAdminRegistry`; `SlaModule`, `CustomerModule`, `RoutingRuleModule`, `SupportQueueModule`, `ServiceCatalogModule`, `AdminModule` and `DataAdminModule` contribute their own data-admin resources/actions. `GovernanceModule` contributes its controlled vocabularies (subject/template/control/recurrence/clock/anchor/stage/evidence/follow-up lists as tenant-editable option lists; question types and schedule intervals read-only because their ids are code-backed) and consumes active list values in its metadata and validation. Other built-ins/plugins contribute to the same registry instead of editing core Data management.

### Frontend

#### Frontend authorization contract

`public/assets/js/core/authorization.js` is the single frontend authorization/visibility helper. `store.applyContext()` stores the versioned JSON security catalog (`access`) from `/api/auth/context` on `store.state.access`; `dataSource.getAccessCatalog()` also reads `GET /api/auth/access` when needed.

- Capability checks use `hasCapability(permission)`, `hasAnyCapability(...)` and `hasAllCapabilities(...)` (catalog actor permissions are authoritative, with `store.state.permissions` as fallback). Existing `store.can()` delegates to the same effective permission list.
- Object decisions use `canOperation(objectType, operation, object?, options?)`, `operationAccess(...)` and `canAnyOperation(...)`. The preferred server response shape is a standard boolean operation map, for example `"access": {"read": true, "update": false, "delete": false}` (nested `operations`/`decisions` maps and `{allowed, reason}` values are also accepted). The helper reads that map without inventing role or ACL logic; legacy object `permissions` maps (`canEdit`, `canDelete`, etc.) are ignored. Object-gated actions deny by default when the operation or metadata is missing. A page may pass `capabilityFallback` only for a type-level catalog capability check when no object decision exists; it is never used to reconstruct role or ACL rules.
- Visibility uses `isVisible(object)` and `visibleObjects(list)`: explicit `access.read`/`access.view` decisions control visibility, `hidden: true`/`visible: false` always hide, and missing metadata denies unless a caller explicitly opts into `allowUnannotated`. Pages must not render inaccessible object data.
- `routeDecision(route, options)` / `canAccessRoute(...)` evaluate app/plugin enablement first (`disabled`) and then coarse any-of/all-of capabilities (`forbidden`); the router guard uses this for UX and renders the existing contextual 403 page. `canSeeNavItem(item)` applies app enablement, `permission`, `anyPermission` and `ownerOnly` rules for sidebar entries.
- The server remains the security boundary. Frontend helpers only hide/disable controls and avoid rendering inaccessible data; editing local JS state cannot grant API access. All app pages consume standard `access`/`accessMap` decisions and catalog capabilities without page-local legacy permission fallbacks; representative consumers include Work item detail, Tiny Tickets incident detail/major-incident widgets, service-request detail actions, shared workflow panel, change detail, release detail, asset/config register, DCIM rack controls, knowledge detail actions, problem detail actions, customer/contract actions, improvement register, saved-view controls, Doc Drawer space/page/file/comment/manifest controls, Scope Crepe project/work-item/sprint/standup/ceremony/PRINCE2 controls, project access modal and attachment delete controls. `WorkItemService`, `TicketService`, `MajorIncidentService`, `ServiceRequestService`, `TaskService`, `ApprovalService`, `ChangeService`, `ReleaseService`, `AssetService`/`AssetTransformer`, `KnowledgeService`, `ProblemService`, `CustomerService`, `ImprovementActionService`/`PirService`/`FeedbackService`, `ViewService`, `ServiceProfileService` and `ReportingService` emit standard `access` maps.

- `public/assets/js/modules/*.js` are frontend module descriptors. Each exports `id`, lazy `routes` (`load` + `exportName` + optional `permissions`) and `nav` entries (section, order, item).
- `public/assets/js/modules/index.js` is the frontend module registry.
- `public/assets/js/app.js` consumes the registry to register guarded routes and lazily import page chunks; it only hard-codes the public bootstrap routes (`/`, `/setup`, `/login`, `/unsubscribe`).
- `public/assets/js/config/navigation.js` builds sidebar sections from the same registry instead of maintaining a second hard-coded list.
- Forms are rendered by one shared `ui/form-renderer.js`; pages only orchestrate data loading and actions through the shared `dataSource`.

## App module contract, cross-app adapters and events

Apps are deployment contracts as well as UI/API modules. `config/plugins.json` declares each app's `storage` (`namespace`, `migrations`), `frontend` (`mode: bundled|remote`, `mount`), `api` (`base`, `canonical`), `provides`, `requires` (provider.scope requirements), `events` and existing manifest/module/API metadata. `PluginCatalog::contract()` exposes this contract; `AppModuleInterface` defines the same contract for module implementations, and manifest-owned module classes implement it through `AppModuleContractTrait` (checked against the manifest catalogue by the test suite). `ModuleRegistry::appModules()` exposes the app-id contract map. `AppContextService` builds `TenantContextDTO`/`AppContextDTO` (tenant identity/branding/storage profile, app namespace/binding/blob directory, frontend/API metadata and effective grants) so app runtimes are constructed from tenant + app context rather than a global store or raw tenant id.

App resources declare `ScopedResourceDefinition` entries for reusable scoped query/filter/sort/pagination/access-map/version helpers (`docs/scoped-resources-and-settings.md`), and custom app settings documents declare typed `AppSettingsDefinition` schemas handled by `AppSettingsService` (validation, encrypted/write-only secrets, permissions, audit, export policy and read-only rejection). Domain mutations publish typed events through `DomainEventPipeline` (`$app->domainEvents`), which keeps `AppEventService` outbox/webhook delivery and projects declarative notification and audit definitions from providers; see [`domain-events.md`](domain-events.md). Cross-app communication uses provider operation descriptors (`AppProviderOperation`, returned by each runtime provider's `operations()`) registered in `ProviderOperationRegistry`. Each descriptor declares provider/name, required scopes, actorless allowance, mutating/idempotent metadata, HTTP method/path/aliases, handler, success status and response metadata once. `ProviderOperationDispatcher` serves both local `LocalAppApiClient` calls through `AppProviderRegistry` and HTTP calls through `ProviderOperationController` at `/api/apps/{provider}/{operation}`; boundary checks enforce delegated app token/audience, calling/provider app enablement, tenant grants, token scope subset, actorless allowlist (operation metadata plus readable manifest `actorlessOperations` fallback) and correlation/idempotency propagation with structured `{data}`/`error` envelopes and `provider_*` errors. Legacy `/api/tiny-tickets/v1/portal/...` paths delegate to the same dispatcher, keeping payloads, statuses and error codes identical. Scope Crepe connector operations (`projects.show`, `work_items.list`) and Tiny Tickets customer operations used by Sale Sail are exposed through the same contract. Shared `RemoteProviderClient` owns token-provider calls, hardened transport execution (`ProviderHttpPolicy`/`ProviderHttpExecutor`), JSON envelope decoding and provider error mapping for `HttpAppApiClient`, `HttpWorkPlazaApiClient` and `HttpSaleSailCustomerApiClient`; per-tenant remote endpoints live in `app_provider_endpoints.json` (encrypted credentials, sanitized summaries). `LocalWorkPlazaApiClient`, `LocalSaleSailCustomerApiClient` and Doc Drawer's `ScopeCrepeProviderClientInterface` preserve the same consumer interfaces. Actorless provider credentials carry no user row; operation descriptors declare actorless operations (deny-by-default), tenant grants/scopes still apply, and actorless HTTP paths are derived from declared actorless provider operation paths/aliases (`ProviderOperationRegistry::allowsActorlessPath`) so callback endpoints such as `/api/skywriter/provider/*` require no hard-coded app path switchboard. Apps must not read another app's repositories/tables directly; they call the provider contract or consume an owned projection/event.

`AppEventService` provides a tenant-scoped app event outbox/inbox (`apps/<appId>/events.json` in the producer namespace and `apps/<consumerApp>/event_inbox.json` in the consumer namespace) with idempotency keys, correlation ids, secret redaction, cross-app `dispatchTo()` fan-out and inbox deduplication. Domain services emit their declared events after mutations (for example ticket.created/ticket.updated/ticket.closed, change.approved, service_request.created, project.created, work_item.completed, drawer page/file events, Work Plaza request/product events, Sale Sail lead/won events, lifecycle stage changes and privacy completions). In the monolith a local dispatcher processes events; a split deployment can replace it with an external event bus adapter without changing domain logic. Cross-app database transactions/joins are not the integration path.

## Policy authoring and route authorization coverage

Object authorization has one authoring path: an app module implements `AuthorizationPolicyContributorInterface::authorizationPolicy()` and returns an `appId` plus `objectTypes` with operations, permission/tenant-permission predicates, resource scopes (`queue`, `ci`, `project`, `drawer`, `team` over shared kernel Teams & groups, `tenant`), optional role grants, override roles and domain `acl`/`ownership`/`constraint`/`visibility` hooks. `App` registers each contributor with the app id from `config/plugins.json`; `AuthorizationPolicyRegistry` validates every operation, permission, role, scope type and hook before exposing the versioned catalog. Domain services construct policy objects and delegate decisions to `AuthorizationService`; controllers remain thin and return standard boolean `access` maps. Domain state/workflow rules stay in constraint hooks or service validation, not in the generic resolver or frontend.

`RoutePolicyCatalog` (`src/Services/RoutePolicyCatalog.php`) maps every active module route to its policy object type/operations or an explicit `public`, `auth` or `dynamic` classification (attachments are authorized by their owning entity policy). `bin/openapi.php` scans module route declarations, emits `x-tiny-tickets.policy`/`x-tiny-tickets.coverage` metadata per operation and embeds the policy catalog, and `php bin/openapi.php --check` (also part of `npm run test:all`) fails on route or policy drift. Keep `docs/api/openapi.json` in sync with `php bin/openapi.php --write` whenever routes or policy descriptors change.

## Adding or customising something

- **New form or form edit:** add/edit `config/forms/<name>.json`. No PHP/JS switchboard edit is required to serve it.
- **New domain value / category / SLA target / CI type:** edit the owning `config/itsm/<domain>.json` fragment.
- **New page in an existing module:** add the page under `public/assets/js/pages/` and add a route (and optional nav entry) to that module's descriptor.
- **New backend endpoint in an existing module:** add the controller method and register the route in the module's `registerRoutes()`.
- **New object authorization policy:** implement `AuthorizationPolicyContributorInterface::authorizationPolicy()` on the owning module and return object types/operations/role grants/hooks; the shared registry validates it at startup and includes it in the security catalog. No core authorization code edit is required.
- **New management module:** add a `ModuleInterface` implementation in `src/Modules/`, return it from the owning runtime provider's `modules()` method (or register a manifest app runtime provider), add a frontend descriptor to `public/assets/js/modules/index.js`, and add its form/config fragments. Shared auth, tenant scoping, store and metadata pipeline are reused automatically. If it owns editable option lists/taxonomies or maker-checker data-admin collections, implement `DataAdminContributorInterface` and declare the lists/resources/actions/permissions there; no core Data management code changes are needed.
- **New tenant-editable vocabulary/list:** implement `contributeDataAdmin()` with an `optionLists` entry (base entries + actions + fields + permissions) and consume it through `DataListService::optionsFor()`; it automatically appears in the core Option lists UI/API and metadata. For a bespoke admin collection, register a `resources` descriptor with action endpoints and approval/audit mode so maker-checker staging, audit summaries and catalog metadata apply automatically.

## Shared backends and boundaries

- **Persistence:** each module has a repository contract in `src/Contracts/` and a JSON implementation in `src/Data/Json/` sharing `JsonFileStore`. A local JSON platform control plane sits above physically isolated tenant volumes (`TenantStorageRouter`): each tenant owns a JSON directory, SQLite file or dedicated PostgreSQL database plus its blobs, cold archives, jobs, outbox, mail queues and app namespace (`apps/<appId>/`). `StorageCapabilitiesDTO` exposes per-tenant backend limits and `tests/storage_contract.php` is the shared repository contract harness. Swapping the backend means implementing the contract, not rewriting handlers/UI. See [`storage.md`](storage.md).
- **Tenancy, auth and permissions:** all requests go through `AuthService`/`AuthContextDTO`; modules call `$ctx->can(...)` and scope queries by `$ctx->tenant->id`.
- **Object authorization and grants:** policy contributors declare object/operation semantics through `AuthorizationPolicyContributorInterface`; the shared `AuthorizationPolicyRegistry`/`AuthorizationService` produce decisions and the security catalog, while `AccessGrantService` (`access_grants.json`) stores reusable additive ACL grants with domain validators/gates and principal matching helpers. Legacy per-app role matrices and compatibility readers are retired; app ACL documents are canonicalized offline by `bin/migrate-*` commands where an app keeps a thin domain ACL adapter, and `accessGrants` is included in tenant transfer.
- **Route/API contract:** `RoutePolicyCatalog` and `bin/openapi.php` generate/check the versioned OpenAPI 3.1 contract and route authorization metadata against active module routes and the same core policy registry; see [`api-contract.md`](api-contract.md) and [`api/bot-actors.md`](api/bot-actors.md).
- **Sequence numbering:** per-tenant counters are exposed through `SequenceRepositoryInterface`, with prefixes configured per module in `config/itsm/app.json`.
- **Metadata:** `/api/auth/context` is assembled once by `MetaService` and enriched by module contributors; forms declare their option sources by metadata key.
- **Frontend transport:** all modules use `dataSource`/`http` and shared DOM/shell helpers; no page talks to storage directly.

## Honest boundaries

- Lifecycle transition enforcement still lives in each module's service handler (for example `ChangeService::approve()` or `ProblemService::transition()`), reading status vocabularies from that module's config fragment. Making every transition declarative is a possible next step, but the rules are isolated per module rather than centralised.
- `App` remains a dependency-free composition root for kernel infrastructure. `AppServiceRegistry` holds provider-declared lazy service factories with explicit dependency ordering/cycle/missing-service validation; `AppRuntimeRegistry` supplies provider modules and `AppContractRegistry` resolves explicit cross-app contracts (`scope_crepe.references`, `drawer` references/evidence, `tiny_tickets.references`, `sale_sail.attachment_entities`). Cross-app IDs are validated through these contracts instead of importing another app's repository; Governance subject lookups remain a documented core read-model/aggregator boundary (assets, customers, contracts and projects are read-only reference projections).
- The reporting service reads across asset, incident, change, problem, service-request and knowledge repositories; it is exposed by the SLM module as a read-model rather than owning those stores.

## Extending the application (moved from README)

> Reference material moved from the former README during the #75 documentation cleanup; kept here so no detail is lost.

- **Design vision and contributor guide:** start with [`docs/design-vision.md`](design-vision.md) for architecture principles, built-in vs plugin/app ownership, central mechanisms, dos/don'ts and the feature checklist; read [`docs/authorization-layering.md`](authorization-layering.md) for the role/visibility/auth stacking and enterprise layering boundaries.
- **Architecture overview:** see [`docs/architecture-modules.md`](architecture-modules.md) for the module vision, shared registries (backend `ModuleRegistry`, `FormRegistry`, frontend module descriptors) and how to add a module/form/config fragment.
- **Design system/render rules:** see [`docs/design-system.md`](design-system.md) for tokens, HTML template markers, shared components, domain decorators, declarative bootstrap-table cells and the raw API value/unit contract.
- **Add a form template:** add `config/forms/<name>.json` - `FormRegistry` auto-discovers it and `GET /api/meta/forms/<name>` serves it immediately; no allow-list edit is needed. Field types supported by the renderer include `text`, `email`, `password`, `number`, `color`, `tel`, `url`, `date`, `datetime-local`, `textarea`, `select`, `autocomplete` (searchable combobox backed by `options`, `optionsSource` or metadata; hidden canonical id; optional `filterByField`/`filterAllValue` dependent filtering and `allowCustom`/`allowCustomIf` for explicitly allowed manual ids; existing ids resolve to labels or an existing-value fallback), `checkbox`, `checkbox-group`, `role-assignments`, `key-value` (name/value lines serialized as an object; set `keyOptionsSource` or `keyOptions` to render the key as a select, and `valueType: "number"` with optional `valueMin`/`valueMax` for numeric limits), `list` (repeatable row list with per-item subfields serialized as an array) and `computed`. Sections whose fields are all hidden by `visibleIf` are hidden automatically (used by the asset form for type-specific sections).
- **Add a status, priority, category, channel, impact, urgency, resolution code, role or permission:** edit the owning fragment in `config/itsm/` (`incidents.json`, `roles.json`, `permissions.json`, ...). Workflow transitions live under `workflow` in `incidents.json`; SLA targets and matrix under `priorities`/`priorityMatrix` (`incidents.json`) and `slm.json`. If you add a workflow status, add it to `statuses` (and `activeStatuses` if it counts as open). Code reads these definitions dynamically.
- **Add or change a CI type, lifecycle status, criticality, environment, compliance status or licence type:** edit `config/itsm/assets.json`. Type-specific form fields are declared in `config/forms/asset.json`, cleaned up in `AssetService::cleanAndValidate()` and validated/rendered dynamically from the metadata bundle. DCIM/room/rack option metadata is contributed by `AssetModule`.
- **Add or customise a tenant-managed option list or data-admin resource:** implement `DataAdminContributorInterface::contributeDataAdmin(App)` in the owning module/plugin (built-in Tiny Tickets contributions live in `CategoryModule` for categories/option lists plus `SlaModule`, `CustomerModule`, `RoutingRuleModule`, `SupportQueueModule`, `ServiceCatalogModule` and `AdminModule`). Return an `optionLists` entry with `label`, `description`, immutable `base` entries and optional `actions` (`create`/`update`/`deactivate`), `fields`, `managePermissions`/`viewPermissions`/`approvePermissions`, or a `resources` descriptor with `actions` maps (`method`+`path`), `approval`/`auditOnly`, `pathPrefixes`/`excludePaths`, `area`/`areaPrefixes`, and `submitPermissions`/`managePermissions`/`viewPermissions`/`approvePermissions`; optionally set `route` for the Data resources tab. Core `DataAdminRegistry`/`DataAdminModule` then expose metadata at `GET /api/data-admin/catalog`, stage maker-checker changes and audit mutations automatically, and enforce option-list actions/fields/permissions. Add the form/config base entries under `config/itsm/` as before, and point form fields' `optionsSource` at the new metadata key or generic `dataListKeys`.
- **Onboard newcomers with a demo tenant:** use the setup-wizard checkbox, **Tenants -> Add demo tenant**, or `php bin/seed-demo --tenant`; remove it from **Tenants** with the trash action (cascade-deletes all tenant data). See [`docs/demo.md`](demo.md).
- **Lock a demo deployment read-only:** set `TINY_TICKETS_READ_ONLY=1`; mutating API calls return 403 `read_only`, while login, listing and downloads work without writing auth metadata. Combine with read-only data-directory permissions (`chmod`) after seeding for defence in depth; see [`docs/demo.md`](demo.md).
- **Add or change attachment rules:** edit `config/itsm/attachments.json` (`attachments.allowed` MIME/extension specs and per-entity size/count limits). See [`docs/attachments.md`](attachments.md) for the security model.
- **Archive policy:** run `php bin/archive-records --days=90` from cron; retention is controlled by `--days` and the terminal timestamp/year fields documented in [`docs/archiving.md`](archiving.md).
- **Background jobs:** run `php bin/job-worker --once --limit=20 --lease=60 --json` from cron/systemd and `php bin/send-reports` for due scheduled KPI reports, or enqueue core jobs with `php bin/job-worker --enqueue=sla_check --tenant=<slug> --payload='{"dryRun":true}'`; inspect with `--inspect`/`--dry-run`. See [`docs/jobs.md`](jobs.md).
- **Add a routing strategy:** add its definition to `routingStrategies` in `config/itsm/routing.json`, then implement the assignment branch in `RoutingEngine::route()` (`src/Routing/RoutingEngine.php`). Rules store their own strategy. A rule with `strategy: "group_default"` resolves to the target group's `routingStrategy` (configured on the group form); any other rule strategy overrides the group default for that rule. Update the `least_load`/`round_robin`-style member selection and the groups' default options as needed.
- **Add or change a change type, risk, impact, category or status:** edit `config/itsm/changes.json`. Statuses carry a `group` (`current`, `upcoming`, `past`) used by the overview; the workflow rules themselves are enforced in `ChangeService` (see `approve()`, `start()`, `complete()`, `cancel()`), so update those methods when adding new transitions.
- **Add an authentication provider (SSO/OIDC/SAML):** implement `TinyTickets\Auth\AuthProviderInterface` (`name()`, `credentialsFingerprint(Request)`, `authenticate(Request): ?UserDTO`). Return/provision a `secrets.json` `UserDTO` so roles, tenants, scoped assignments, sessions and CSRF continue to work. Register the provider in `App::makeAuthManager()`; no controller or UI changes are needed. Per-tenant LDAP/AD is already built in via `DirectoryService`/`LdapClient`.
- **Add an email trigger/template:** extend `NotificationService::queue()`/`compose()` in `src/Services/NotificationService.php` and update/add templates in `src/Mail/templates/`. Core only renders/queues; mail transport and filters live in `src/MailAgent/` / `bin/mail-agent`.
- **Add a mail filter plugin:** configure a per-account `filters` command in the agent JSON; the executable receives the JSON envelope on stdin and returns `{action, reason?, message?}` - see [`docs/mail-agent.md`](mail-agent.md).
- **Add a CI discovery plugin:** implement any executable receiving the context JSON on stdin and emitting full CI JSON definitions on stdout (see `plugins/nmap_discover.py` and [`docs/ci-discovery.md`](ci-discovery.md)).
- **Add a page/route or navigation entry:** add the page under `public/assets/js/pages/`, then add a lazy route and/or nav entry to the owning subsystem descriptor in `public/assets/js/modules/<module>.js` (registered in `public/assets/js/modules/index.js`). `app.js` and `navigation.js` consume the registry; no central route list edit is needed.

Known limitations:

- **Data administration follow-ups:** generic schema-driven custom collection editing, field-level role permissions and resource-specific approval routing/list-specific submit permissions remain the Data administration backlog item in [`docs/itsm-modules.md`](itsm-modules.md#backlog--next-ideas).
- Browser UI copy is localized in English, German and Russian; outbound email templates remain English-only.
- Business calendars support weekly intervals, holidays and IANA timezones with tenant per-priority/request/change SLA policies; advanced multi-team OLA/SLA underpinning contracts remain follow-up design work.
- JSON files are suitable for small teams. Every JSON mutation rewrites a whole tenant document under a lock; each tenant can instead use its own SQLite file or dedicated PostgreSQL database with the same repository contracts, scoped indexed search, archive partitions and read-only mode. Backend changes/upgrades use tenant backup/restore into a fresh volume, not storage migration. Durable tenant-runtime jobs/leased worker, bounded reporting read models/KPI reports, customer/contract dashboards, scheduled CSV report delivery, CSV exports and offline snapshots are implemented (see [`docs/jobs.md`](jobs.md), [`docs/reporting.md`](reporting.md) and [`docs/storage.md`](storage.md)); HA/read-replica topology remains backlog.
- Core has no direct SMTP/IMAP transports and no background retry worker for mail; mail delivery requires a configured `bin/mail-agent` process. Governance lifecycle policies/legal holds and privacy erasure tooling implement retention enforcement; password reset/invite, OIDC SSO, MFA/session controls and auth audit (#78), SCIM/quotas (#79), attachment/retention hardening (#80) and field-level permissions/delegated administration/HTTP session hardening (#81) are implemented. Inbound email ticket creation/parsing is intentionally only the not-recommended skeleton; provider extensions (aliases, custom mail backends) live in agents/plugins.
- LDAP/AD integration supports one directory connection per tenant using simple bind + subtree search over LDAPS/StartTLS, just-in-time/on-demand user provisioning from directory entries, AD/LDAP group-membership to non-privileged role mappings with manual-assignment preservation, and admin-triggered directory group refresh (no SASL/Kerberos/OAuth, background directory-sync daemon or SCIM/deprovisioning). Service accounts in LDAP tenants are linked to a directory entry for identity provenance but authenticate at runtime with local Tiny Tickets API tokens, not LDAP binds; integrations that have no user actor can use opt-in actorless provider principals without creating directory entries.
- **Shared scoped resources and typed app settings:** [`docs/scoped-resources-and-settings.md`](scoped-resources-and-settings.md) documents declarative resource scope/query/access/version helpers and typed app settings (encrypted/write-only fields, permissions, audit, export policy, read-only) with the migrated task/approval and Governance settings paths (#86).
- **Domain events and projections:** [`docs/domain-events.md`](domain-events.md) documents declarative event, notification and audit projection definitions, recipient resolvers, sanitisation, actorless audit and migrated call sites (#85).
- **Product backlog:** product goals/backlog/outcome workspace; product area hierarchy/cross-product risks; portfolio inventory/cost/chargeback/demand/prioritisation; strategy-to-outcome traceability; team capacity/skills/handoff view; unified service/product risk register; #70 team scope/manager seam over shared Teams & groups, #72 team-owned Doc Drawer scoping, #73 app-scoped data management views, #71 team-scoped Sale Sail ownership/mail sharing modes, #74 design vision/contributor guide, #75 README cleanup and #76 Sale Sail mail examples/visibility matrix are implemented; 3.x install-to-install app federation/standalone app frontends/identity federation/stateless PostgreSQL HA (#87-#90); built-in Skywriter autonomous infrastructure control plane (#77); shared app framework abstractions: generic provider HTTP/client layer (#82), declarative storage/transfer descriptors (#83), auto-composed modules/services and cross-app contracts (#84), declarative event/notification/audit pipeline (#85) and shared scoped CRUD/policy/app-settings helpers (#86); advanced cross-parent workflow orchestration; DCIM cable/patch-panel management and capacity heatmaps. See [`docs/product/application-model.json`](product/application-model.json) and [`docs/itsm-modules.md`](itsm-modules.md#backlog--next-ideas).
- API tokens are per-user with a fixed set of token types (`full`, `mail_gateway`, `sale_sail_inbound`, `sale_sail_mail_gateway`, `ci_register`, `ci_register_update`); there is no OAuth/OIDC authorization server.
- Asset/DCIM management does not yet cover contract/cost workflows, cable/patch-panel management or capacity heatmaps; custom fields cover simple extra attributes, and protected attachments are available on CI records. The demo seeder is for sandbox/demo use only (weak `demo@northwind.example / demo` credentials). Decommission history is cleared on reactivation. The example nmap plugin requires nmap and appropriate privileges.
- Change management is intentionally lightweight: one approving change manager (four-eyes) rather than a multi-member CAB workflow with voting/delegation; releases group changes with go/no-go checks and deployment outcomes, while environment/pipeline automation and monitoring connectors remain future integrations; collision checks consider shared affected CIs and planned windows (not staff availability, maintenance calendars or CI dependencies). Decommissioning an asset checks linked open incidents but not upcoming changes. SLA alerts to queue owners are implemented through `SlaAlertService` and the durable `sla_check` job handler.
- Single-process PHP built-in server is for development; use Apache/Nginx with PHP-FPM for real deployments.

## Repository architecture map and layering (moved from README)

> Reference material moved from the former README during the #75 documentation cleanup; kept here so no detail is lost.

```text
config/
  config.php            runtime configuration and environment variables
  itsm/                 per-domain ITSM definitions (app, roles, permissions, field-access facets,
                         delegated admin areas, incidents, changes, assets, problems,
                         service_requests, knowledge, slm, routing, shared)
  forms/*.json          per-type form templates auto-discovered by FormRegistry
bin/
  mail-agent            outbound SMTP agent + IMAP DSN/bounce checker (CLI)
  mail-inbound-agent    optional NOT RECOMMENDED skeleton inbound agent
  ci-discovery          CI discovery / autoregistration CLI
  seed-demo             seed the full ~100-server demo tenant (demo@northwind.example / demo login)
  install               scriptable first-run setup and full tenant export restore (see docs/install.md)
  tenant-backup         portable whole-tenant backup package (--tenant=SLUG --output=FILE)
  tenant-restore        restore a tenant backup into a fresh tenant volume (--file=FILE [--storage-driver=...])
  storage-benchmark     synthetic 100k+ search-path smoke/benchmark for SQLite or PostgreSQL (see docs/storage.md)
  archive-records       move old closed records into data/tenants/<tenantId>/archive/<year>/ (cron-friendly)
  migrate-json-layout   offline migration from flat generation-1 JSON files to tenant-scoped generation-2 layout
  rotate-app-secret     offline app-secret rotation: re-encrypt stored secrets and invalidate old ttapp_ tokens (--new-secret=HEX64|--generate [--dry-run])
  migrate-sale-sail-approvals offline migration adding offer approval/wording/type/sent fields, linking legacy offers to opportunities and normalising legacy mail approval data
  migrate-tenant-approval-policy offline migration adding the per-tenant strict four-eyes flag and normalising legacy approval self-approval flags
  migrate-remove-api-label-fields offline migration removing stored approval display labels and composite CI snapshot labels from tenant data
  migrate-ci-option-lists offline migration creating tenant location/OS entries for legacy CI values still referenced by assets
  migrate-knowledge-quality offline migration adding knowledge owner/review fields and initial version snapshots (dry-run, JSON and SQLite)
  knowledge-review     read-only report of published knowledge articles with overdue or upcoming review dates
  migrate-governance-compliance offline migration adding obligation evidence acknowledgement fields and assessment/finding approval-chain linkage fields
  migrate-access-grants offline idempotent normalizer for tenant core access grant documents (dry-run, JSON and SQLite)
  migrate-drawer-grants offline idempotent normalizer for Doc Drawer drawer/node ACL entries (dry-run, JSON and SQLite)
  migrate-project-grants offline idempotent normalizer for Scope Crepe project_access.json ACL documents (dry-run, JSON and SQLite)
plugins/
  nmap_discover.py      example discovery plugin using nmap OS/service fingerprinting
public/                 web root
  index.php             front controller: security headers, HTML shell, /api dispatch
  router.php            router script for the PHP built-in server
  .htaccess             Apache rewrite to index.php
  assets/
    css/tokens.css      semantic tone/theme tokens
    css/app.css         application layout and component styles
    css/components.css  semantic component tone classes, alert and template primitives
    css/plugins.css     project/plugin/roadmap/stand-up/ceremony/Doc Drawer styles
    templates/          native <template> layouts and shared UI components
    pages/              static JSON page descriptors (standard list screens)
    js/
      app.js            browser entry point; registers routes from the module registry
      modules/          frontend module registry (routes, lazy pages, navigation per subsystem)
      theme-init.js     applies saved theme before first paint
      core/             dom, http, router, store, theme
      data/             data-source.js (HttpDataSource), index.js (shared dataSource)
      pages/            page orchestration; forms are rendered from config/forms/*.json
      dto/definitions.js  JSDoc DTO shapes
      transformers/     view-models.js (DTOs -> view models)
      i18n/             key-based message runtime + lazy en/de/ru static catalogs
      ui/               view.js (template runtime), components.js, decoration.js, decorators/, formatters.js,
                        page-descriptors.js + list-screen.js, form-renderer, table, modal, shell, page-error, ticket-widgets
      config/navigation.js  permission-filtered sidebar built from the module registry
    vendor/             locally bundled Bootstrap, Bootstrap Table, Bootstrap Icons, jQuery
src/                    PSR-4-style namespace TinyTickets (src/Autoload.php)
  App.php               composition root: shared repositories/services, module registry and auth providers
  Modules/              backend module descriptors registered via ModuleRegistry (routes + metadata)
  Forms/FormRegistry.php auto-discovers config/forms/*.json templates
  Auth/                 AuthProviderInterface, AuthManager, BasicAuthProvider, CredentialVerifier,
                        UserDirectoryProviderInterface, LocalUserDirectoryProvider,
                        LdapUserDirectoryProvider, UserDirectoryManager, LdapClient, LdapException
  MailAgent/            CLI agent runtime: AgentRunner, InboundAgentRunner, SmtpClient, ImapClient,
                        ApiClient, MimeBuilder, FilterRunner, MessageParser
  CiDiscovery/          DiscoveryRunner for bin/ci-discovery
  Contracts/            repository interfaces (including mail queues and tenant directories)
  Data/Json/            JsonFileStore and JSON repositories
  Dto/                  typed data transfer objects
  Transformers/         output/input transformers (tickets, assets, changes, users, groups, outbox, ...)
  Services/             Auth, Directory, Setup, Ticket, Sla, Group, User, Tenant, RoutingRule,
                        Asset, Change, Notification, MailQueue, MailAgent, Privacy, Meta, LoginThrottle
  Routing/RoutingEngine.php
  Mail/templates/       notification email templates (customer + staff) rendered by core
  Controllers/          thin HTTP controllers
  Core/                 Request, Response, Router, Session, HttpException
  Support/              Dates, Html, Ids, Input, ItsmConfig, Roles, Crypto
tests/run.php           dependency-free test suite
docs/                   design-vision.md, authorization-layering.md, mail-agent.md, ci-discovery.md, roles-and-directory.md,
                        problem-management-next-release.md, archiving.md, governance.md, attachments.md,
                        change-templates-and-calendar.md, release-management.md, sla-calendars.md, continual-improvement.md, tenant-transfer.md,
                        customers.md, views.md, vulnerabilities.md, design-system.md, i18n.md, install.md,
                        knowledge-quality.md, auth-hardening.md, authorization-hardening.md, user-notifications.md
data/                   runtime JSON documents and locks (not web-served)
```

**Backend layering**

1. **Contracts** (`src/Contracts`) define persistence interfaces: `UserRepositoryInterface`, `TenantRepositoryInterface`, `GroupRepositoryInterface`, `AssetRepositoryInterface`, `TicketRepositoryInterface`, `ChangeRepositoryInterface`, `RoutingRuleRepositoryInterface`, `OutboxRepositoryInterface`, `MailQueueRepositoryInterface`, `TenantDirectoryRepositoryInterface`, `SequenceRepositoryInterface`.
2. **Data/Json repositories** implement those interfaces over `JsonFileStore`. The store guards every file with a sibling `.lock` file (`flock` shared for reads, exclusive for mutations), writes to a temporary file and replaces the target atomically with `rename()`.
3. **DTOs** (`src/Dto`) carry typed aggregates between layers.
4. **Transformers** (`src/Transformers`) convert DTOs to API view models (output) and normalise raw create/update input (`TicketInputTransformer`, `AssetInputTransformer`, `ChangeInputTransformer`). Presentation labels, SLA state, capability flags and full/basic visibility filtering are computed here.
5. **Services** (`src/Services`) hold business rules: workflow, SLA, routing (`Routing/RoutingEngine`), scoped access checks, setup, authentication/LDAP (`Auth/`, `DirectoryService`), asset/CMDB lifecycle, change approval and collision handling, message queues/outbox (`NotificationService`, `MailQueueService`, `MailAgentService`) and privacy. Network mail I/O lives only in `src/MailAgent/` CLI agents.
6. **Controllers** are thin: they authenticate, read the request, call a service/transformer and return `Response::json()`.

**Browser layering**

- `assets/js/data/index.js` creates the shared `HttpClient` and exports `dataSource = new HttpDataSource(http)`. This is the **only** place pages fetch from; they never call `fetch()` directly.
- `assets/js/data/data-source.js` defines `HttpDataSource` with one method per backend operation (for example `listTickets`, `getTicket`, `updateTicket`, `addComment`, `testRouting`, `unsubscribe`).
- `core/` provides HTML escaping and toasts (`dom.js`), JSON HTTP + CSRF + error normalisation (`http.js`), hash routing (`router.js`), session/permission state (`store.js`) and theme handling (`theme.js`).
- `dto/definitions.js` holds JSDoc typedefs kept in sync with the PHP DTOs; `transformers/view-models.js` turns DTOs into display models.
- `ui/form-renderer.js` renders JSON form templates, `ui/table.js` wraps bootstrap-table and normalises declarative `cell` renderers, `ui/modal.js` provides dialogs, `ui/shell.js` builds authenticated and public layouts, and `pages/*.js` implement each screen. `ui/view.js` + `ui/components.js` + `ui/decoration.js` + `ui/decorators/*.js` provide the template runtime, shared components and domain value decoration; `ui/formatters.js` formats raw numbers/money/units with `Intl`. `config/navigation.js` defines the sidebar; it is filtered by permissions.

**Replacing the backend or frontend**

- **Backend:** implement the `src/Contracts/*` interfaces with another storage backend, then rewire the corresponding lines in the composition root `src/App.php` (repositories). Services, controllers and the API shape stay unchanged. Mail transport is externalised to `bin/mail-agent` / the agent API.
- **Frontend:** implement a class with the same methods as `HttpDataSource` and export it as `dataSource` from `public/assets/js/data/index.js`. Pages and UI components need no changes.
