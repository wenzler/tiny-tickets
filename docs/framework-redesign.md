# Framework redesign: kernel object/method model, team ownership and effective access

**Status:** design accepted for implementation in phases; no framework porting in this phase.
**Scope:** kernel contracts, shared role/ownership model, effective-access/query projection and framework-owned UI runtime.
**Out of scope for this phase:** porting individual apps. App porting happens one by one after the framework contracts and runtime are in place.

This design supersedes the provisional `UiGatekeepingContributorInterface` / `UiGatekeepingService` / `access.ui` / `core/gatekeeping.js` addition. That layer manually listed Skywriter views in PHP, duplicated route/sidebar/form metadata and introduced a second authorization-like projection. It must be removed as the new model replaces it, not extended.

## 1. Why the current shape is wrong

Tiny Tickets already has strong pieces, but they are not one framework model:

| Concern | Current location | Problem |
| --- | --- | --- |
| Object authorization | `AuthorizationPolicyContributorInterface` / `AuthorizationPolicyRegistry` | Declares object types and operations separately from HTTP routes, forms, screens and ownership. |
| HTTP endpoints | Each module registers routes/controllers manually; `RoutePolicyCatalog` maps them afterwards for OpenAPI | Routes, method semantics, policy operations and query rules can drift apart. |
| Resource queries | `ScopedResourceDefinition` / `ScopedResourceService` | Reusable, but disconnected from object trees, endpoints, UI query controls and navigation. |
| Forms and screens | `config/forms/*.json`, `public/assets/pages/*.json`, `ui/list-screen.js`, `ui/detail-screen.js`, templates | Data-driven pieces exist, but app pages still hand-write fetch calls, actions and shells. |
| Frontend routes/navigation | `public/assets/js/modules/*.js`, custom sidebar functions in `ui/plugin-sidebar.js`, page modules | Each app owns its own route list, rail/sidebar branch and page chrome. The framework does not run the app UI. |
| Views/gatekeeping | Provisional `UiGatekeeping*` layer and `access.ui` | Another hand-authored declaration beside all the above; synthetic authorization decisions and raw policy/role metadata leaked to the browser. |
| Roles and teams | Flat capability roles plus `team`-scoped assignments; shared `groups` | No first-class manager/owner relation, no consuming-team relation, no universal resource ownership/team scope. Roles behave like tenant-wide capability sets. |

The redesign therefore does not add another registry on top. It makes one **application model** the source for endpoints, authorization, queries, forms/screens, navigation, OpenAPI and the browser's effective-access projection, and makes **manager/team/resource ownership** first-class in the authorization/query model.

## 2. Target architecture

```text
App runtime provider
  ├─ AppModel
  │    ├─ ObjectDefinition tree (roots, children, references)
  │    ├─ MethodDefinition (list/read/create/update/delete/actions)
  │    │    ├─ HTTP mapping + handler binding
  │    │    ├─ authorization operation/scope/ownership rules
  │    │    ├─ query contract (filters/sort/search/scope fields)
  │    │    ├─ input form/schema + output projection
  │    │    └─ UI action placement/labels + audit/event/approval hooks
  │    └─ Screen/view bindings (forms, page templates/descriptors, custom slots)
  ├─ Storage/lifecycle/transfer/provider operations/events/settings (existing app contracts)
  └─ Custom domain components/services (only where generic screens are insufficient)

Kernel
  ├─ validates AppModel + policy + form/template references at composition
  ├─ compiles routes, policy catalog, query contracts, OpenAPI, UI model and navigation
  ├─ exposes one Effective Access projection for the browser
  ├─ dispatches object methods through scoped query/field/authorization enforcement
  └─ renders app shell, object tree navigation, list/detail/form screens and actions

Browser
  └─ generic runtime consumes AppModel + Effective Access; custom components run inside framework chrome
```

The framework owns the runtime. Apps provide domain definitions and domain behaviour, not shells, sidebars, route lists, permission maps or duplicate view declarations.

## 3. Application model (single source of truth)

### 3.1 ObjectDefinition and ObjectTree

An app declares a namespace-qualified object type and its place in the app's object tree:

- identity: `id` (`<app>.<object>`), labels/descriptions, icon, optional plural/child conventions;
- tree: optional `parent` object reference and ordered `children`/root nodes, root-switcher context resolver where an app has multiple workspaces (projects, drawers, teams);
- storage/scope: tenant-scoped or platform-scoped, declared ownership fields (`ownerId`, `ownerTeamId`), team-sharing rules, soft-archive/delete lifecycle;
- policy descriptor: operations derive from methods; hooks (ownership, ACL, constraints, visibility) attach to methods/objects;
- representation: form names for create/edit/filter, output projection/redaction rules, version field and id/tenant field conventions;
- navigation: tree position, group/order/label/icon, default object/view hint (object reference, not URL).

Object trees replace hand-maintained sidebars where practical. Dynamic trees (project tree, drawer tree, team/workspace switcher) are produced by declared tree-root resolvers and generic tree components, not app-specific sidebar HTML.

### 3.2 MethodDefinition

Every endpoint is an object method. A method declares:

- `operation` (`list`, `read`, `create`, `update`, `delete`, action names) and auth policy:
  - required capabilities/role grants, allowed scope kinds, ownership/team relation, ACL/visibility/domain hooks;
- HTTP mapping:
  - verb and path pattern (defaults exist; explicit paths allowed so existing API URLs can be retained during porting);
  - handler binding: generic scoped CRUD/query handler or named app service callback for custom actions;
- query contract (for collection methods):
  - allowed filters (field/operator/type/source), search fields, sort fields, default sort/limit/max limit, scope selectors (`tenant`, `team`, `owner`, `team_consuming`, `accessible`), allowed include/expand keys;
  - validation is generated and enforced by the endpoint dispatcher; unknown or disallowed query parameters fail as validation errors;
- input/output contract:
  - form/schema reference, write allowlist, validation callback/hook where needed;
  - output transformer/projection and field redaction/field-access facets;
- lifecycle/side effects:
  - audit event/action, domain event, approval parent/requirements, read-only kill-switch class, idempotency/version expectations;
- UI action metadata:
  - label/icon/tone, placement (row/detail/global/bulk), confirmation/form modal, visibility derived from effective access.

Standard methods are handled by kernel list/read/create/update/delete/query dispatchers. Custom actions bind to a service method but still use the same method metadata, authorization, query, audit and UI projection.

### 3.3 ScreenDefinition and templates/forms

Screens are compiled from object/method metadata plus existing data-driven UI assets:

- `config/forms/<form>.json` supplies inputs; `FormRenderer` remains the field renderer;
- page descriptors/templates supply page chrome/layout where a standard template is not enough;
- object tree + method UI metadata supplies navigation, action buttons, row/detail bindings and default list/detail screens;
- custom screens/regions are explicit slots registered against a view/object (for diagrams, bespoke workspaces, complex editors). A custom component owns only its domain interaction; the framework still owns shell, navigation, access projection, query validation and route registration.

Ported apps must not keep a separate JS route table, sidebar function or page-shell metadata list.

### 3.4 Startup validation matrix

Composition fails if any model breaks the invariants below:

- every object belongs to one app namespace and has a policy descriptor;
- every method has an auth operation, handler binding, query/input contract and UI/action policy where applicable;
- every route belongs to exactly one method or an explicit `public`/`auth`/provider classification;
- every object/method references existing forms/templates/policy operations and every ported app's menu/route comes from its object/screen model;
- generated OpenAPI route coverage, policy catalog, UI model and query contract agree with the same model (no post-hoc drift catalog).

## 4. Role, manager and team ownership model

Tenant is an isolation boundary, not an organisational department. The redesign separates capabilities from organisational relationships.

### 4.1 Concepts

- **Capability role**: a named set of capabilities/permissions (`app:skywriter:vm_manager`, `app:sales:rep`, etc.) with allowed scope kinds and optional object/responsibility hints. Role definitions stay in shared `config/itsm/roles.json` + permission bundles and are the only role source used by PHP and the projected browser contract.
- **Team**: the shared kernel team/group entity (`groups.json` / `GroupDTO`), extended with explicit relationships:
  - manager(s) / team-scoped manager role assignments;
  - members/users;
  - optional parent/child team structure later; no duplicate team store.
- **Resource ownership**: every ownable resource declares `ownerId` and/or `ownerTeamId` (or an app-declared equivalent). Ownership is data, not a tenant-wide role grant.
- **Sharing/consumption**: an owning team/resource can share or delegate consumption/use to other teams, users or groups with explicit capabilities. Team members consume resources owned/shared with their team; a team manager manages resources owned by that team and its members' team context.

### 4.2 Standard relationships and authority

| Actor relation to resource | Typical authority |
| --- | --- |
| Owning team manager / resource owner | Manage/update/delete within tenant + object policy constraints; view team/member activity; approve where the policy assigns the manager role. |
| Owning team member/consumer | Read/use/operate resources owned by or shared with the team, limited to method capabilities (for example start/stop/console but not delete or retire). |
| Consuming team member (shared resource) | Only the explicitly granted consumption capabilities; no ownership transfer unless granted separately. |
| Tenant administrator | Administrative/oversight authority explicitly granted by policy; does not automatically become every team's operational owner. |
| Platform operator/administrator | Platform fleet/control-plane authority only; tenant object access only through an explicit grant/tenant role. |
| Approver / separation-of-duties role | Decision authority on matching object/scope approval steps; no implicit fleet/tenant mutation rights. |

`AuthorizationService` gets kernel-level ownership/team relationship hooks built from the object/method definition rather than each app re-emitting ad-hoc ownership closures. Existing `AccessGrantService` and ledger/audit remain additive grant mechanisms for exceptions.

### 4.3 Query scopes

Collection methods declare allowed scope kinds, for example:

- `tenant`: tenant-wide oversight/support roles only;
- `team`: resources owned by the actor's team(s) or shared to them (default for team members);
- `owned`: resources where the actor is owner/manager;
- `consuming`: resources shared with the actor's team for consumption;
- `accessible`: union the policy allows for that method, returned by the effective-access projection.

Scoped queries are generated from the same definitions and enforced server-side on list/count/search/export/detail. Browser filters use the projected query contract; hidden rows never leak through counts or filters.

### 4.4 Shared role definition and landing

Role definitions expose capabilities, labels, allowed scope kinds and optional **default object/scope hints** (for example a Skywriter approver anchors on the approvals object, a tenant operator on their team's VM object, a billing administrator on billing objects). They do not store per-app URL route maps or duplicate sidebar structure. The server derives landing pages from accessible objects/methods and those object hints. The browser receives only the effective-access projection and role display metadata needed for UI; no page checks role IDs.

## 5. Effective access and query projection

Replace `access.ui` with one canonical projection derived from the same `AppModel`, `AuthorizationService`, ownership/team relations and query contracts used by endpoints. Suggested versioned contract: `tiny-tickets-effective-access-v1`.

It contains:

- **Actor/context**: user id/label, active tenant, teams with `member`/`manager` flags, active team context if applicable, platform admin flag;
- **App tree**: enabled apps, root objects and child tree nodes, labels/icons/navigation placement, default landing object/screen;
- **Object decisions**: per object node, visible methods/actions with `allowed` and stable denial code where useful; `list`/`read`/`create`/`update`/`delete`/custom actions;
- **Query contracts**: per list method, allowed filters/search/sort/scope selectors and allowed scope values (for example specific team ids/owned/consuming/tenant), pagination bounds, allowed expands;
- **Field contract**: per form/method readable/writable/redacted fields and write validation facets;
- **UI screen model**: compiled generic screen descriptors (list columns/actions/detail sections/forms) plus custom slot identifiers;
- **No policy implementation leakage**: no full role permission matrices, raw policy hook definitions or synthetic object-scope decisions. UI receives effective decisions and stable capability codes, not the authorization engine's internals.

Endpoints and the projection call the same resolver and object-method/query compiler. A projection decision cannot disagree with endpoint enforcement. The browser generic runtime uses this projection to build navigation, actions, screens and filter controls; API endpoints remain the security boundary and still validate every request.

## 6. Framework-owned UI runtime

The browser runtime becomes generic:

- **App/object navigation**: shell rail/sidebar/breadcrumbs/object tree rendered from the effective-access app tree; no `skywriterSidebarBodyHtml` or app-specific sidebar branches.
- **Route registration**: routes come from the compiled AppModel screen/object definitions or server-projected screen routes; no app `modules/*.js` route list for ported apps. Route guards read the effective-access object/screen decision; API enforcement remains authoritative.
- **Generic screens**: list/detail/create/edit/action screens compiled from object/method metadata + forms + templates/page descriptors + access projection. List screens build only projected filters/sorts/actions and call generated method endpoints; detail screens render projected sections/actions.
- **Custom components**: registered slots for complex interactions (diagrams, special editors, bespoke dashboards). They receive screen context and use generic query/action helpers and projected access; they do not own shell/nav/route metadata or reinterpret roles.
- **Removal of provisional code**: `UiGatekeepingContributorInterface`, `UiGatekeepingRegistry`, `UiGatekeepingService`, `access.ui`, `core/gatekeeping.js`, Skywriter's manual UI descriptor and the Skywriter-specific sidebar branch are deleted/superseded during framework/runtime implementation and the Skywriter port.

## 7. Framework endpoint runtime

The kernel hosts one generic object-method dispatcher:

- resolves route → method → object/scope context;
- runs `AuthorizationService` with declared ownership/team hooks and constraints;
- validates query against the method query contract and runs the scoped query helper/repository;
- validates input against the form/schema, applies field-write facets and version checks;
- invokes generic CRUD handler or bound custom service action;
- runs audit/domain-event/notification/approval hooks declared on the method;
- returns standard `access` maps/fields only where object-level decisions are dynamic.

`RoutePolicyCatalog`, OpenAPI generation and route coverage checks derive from the same method definitions rather than scanning manually registered module routes afterwards. Existing module route registration remains only behind the bounded legacy adapter described in §9.

## 8. Isolation and extensibility invariants

1. **Kernel has no app, role or object switchboards.** No `if ($app === 'skywriter')`, no app-specific sidebar functions in core, no hardcoded role/view matrix in JS or PHP.
2. **App namespace and boundaries.** Object IDs, methods, routes, forms, templates, storage documents and provider operations are app-namespaced. Cross-app data access goes through declared provider operations/grant boundaries only, never another app's repositories.
3. **Tenant isolation first, then relationship scope.** Every model method/resolver starts tenant-scoped; platform objects live in platform scope; team/owner/consumer scopes narrow access and never widen tenant/platform authority.
4. **Declarative metadata is validated, not trusted.** Schema-versioned AppModel descriptors fail composition on missing forms/templates/routes/policies/ownership fields/query fields. The same model generates runtime endpoints, UI model, access projection and OpenAPI; drift checks fail tests.
5. **Data-driven, not hardcoded vocabularies.** Controlled values remain in config/forms/lists; labels/keys are localizable; roles/capabilities are config data.
6. **Remote/standalone apps use the same contract.** The AppModel/effective-access provider operation contract is versioned and accessible to standalone app clients; no core session internals are required.
7. **Lifecycle from day one.** Ownership/team additions declare export/clone remapping, cascade deletion, archive/privacy, audit and offline migration scripts where persisted shapes change. External feeds/workers/SMTP/runtime services stay external providers.
8. **Custom UI is bounded.** Custom components can replace a screen region or bespoke workspace; they cannot bypass framework navigation, route/access projection or server query/authorization enforcement.

## 9. Migration and coexistence plan (no permanent parallel layers)

### Phase A — redesign (this phase)

- This design document, product-model decision and guiding-doc updates.
- No app porting and no new app-facing gatekeeping metadata.

### Phase B — framework core and runtime

- Implement schema-versioned AppModel DTOs/registry, validation matrix and compiler outputs (routes, policy descriptor generation, query contracts, OpenAPI, UI model, effective-access projection).
- Implement kernel ownership/team hooks, team manager/member semantics, resource ownership fields and scoped query compilation.
- Implement generic method dispatcher, generic list/detail/form screen runtime, app tree/sidebar/nav runtime and action rendering.
- Build framework contract tests/fixtures and remove `UiGatekeeping*`/`access.ui` when effective access replaces it.
- Keep one explicit **legacy module adapter** for unported apps during the transition. Rules:
  - unported apps continue using `ModuleInterface` route/meta registration unchanged;
  - ported apps may use only AppModel definitions for their objects (no mixed old/new source for the same object/route/sidebar);
  - no new feature may target the legacy adapter;
  - remove the adapter when all apps are ported. It is migration scaffolding, not a target API.

### Phase C — port apps one by one (later)

Proposed order to prove the model with increasing complexity:

1. **Sale Sail** — already has owner/team `teamId`, manager/rep roles and sharing semantics; best first proof for manager/team ownership, scoped queries and simple CRUD/screens.
2. **Work Plaza** — small self-service object tree; proves catalogue/screens, delegated app boundary and approval/request workflow metadata.
3. **Skywriter** — proves platform vs tenant objects, object tree with children, effective access, role landing without manual view descriptors, and team/ownership for infrastructure resources; remove its provisional gatekeeping/sidebar/page metadata.
4. **Scope Crepe** and **Doc Drawer** — prove dynamic tree-root workspaces (projects, drawers), custom components, ACLs and team-owned spaces.
5. **Governance** — proves read-model/dossier/report screens, larger workflows and approvals.
6. **Tiny Tickets** — largest legacy surface; port by object groups (incidents, changes, problems, service requests, assets/DCIM, knowledge, customers, admin/settings) until all routes/nav/screens use the framework model.

Each port is complete only when its objects/methods/screens/navigation/query contracts/actions/policy are in AppModel, its legacy route/sidebar/page registration is removed, ownership/team scopes are enforced and tested, and OpenAPI/UI model/access projection derive from the same model. Data format changes (for example adding `ownerTeamId` to persisted resources) use offline `bin/` migration scripts; runtime repositories never read old formats.

## 10. Acceptance criteria for the framework phase

- An app fixture can declare objects/methods/forms/screens and receive working generated endpoints, policy enforcement, scoped queries, navigation, list/detail/form UI and OpenAPI from one model with no core edits.
- Manager/owner/team membership/consuming-team scopes work consistently on list/count/detail/mutation/query and effective access; tenant admin/platform operator boundaries remain separate.
- Effective access projection includes object method decisions and allowed query/filter/sort/field contracts; browser UI requires no role/permission checks; API and projection agree in tests.
- Ported apps have no manual JS route list, no custom sidebar branch, no hand-written sidebar/action metadata or duplicate authorization descriptor.
- Kernel source contains no app-specific/role-specific conditionals; startup and tests fail on model drift.
- No new core dependencies; external agents/workers remain outside core.
