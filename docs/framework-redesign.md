# Framework redesign: AppModel, scoped capability RBAC, context and framework-owned UI

**Status:** design accepted; implementation tracked in GitHub milestone [17 — Framework redesign](https://github.com/wenzler/tiny-tickets/milestone/17) as steps **#133–#152**.
**Scope:** kernel contracts, capability/RBAC model, team hierarchy/ownership, context-aware evaluation and effective access, method/query runtime, framework-owned UI, then app ports one by one.
**Cutover rule:** no compatibility layer, no legacy adapter and no dual metadata paths. Steps may leave the working tree/apps temporarily non-functional until their port step lands. A step replaces the previous mechanism outright; the milestone is complete only after all apps are ported and the full suite passes.

## 1. Why the current shape is wrong

Tiny Tickets has strong individual pieces, but they are not one framework model:

| Concern | Current location | Problem |
| --- | --- | --- |
| Object authorization | `AuthorizationPolicyContributorInterface` / `AuthorizationPolicyRegistry` | Separate from HTTP routes, forms, screens and ownership. |
| HTTP endpoints | Manual module route/controller registration; `RoutePolicyCatalog` maps routes afterwards for OpenAPI | Routes, method semantics, policies and query rules can drift. |
| Resource queries | `ScopedResourceDefinition` / `ScopedResourceService` | Reusable, but disconnected from objects, endpoints, UI filters and navigation. |
| Forms/screens | `config/forms/*.json`, `public/assets/pages/*.json`, `ui/list-screen.js`, `ui/detail-screen.js`, templates | Data-driven pieces exist, but apps still hand-write fetch calls, actions and shells. |
| Frontend routes/navigation | `public/assets/js/modules/*.js`, custom sidebar functions, bespoke page modules | Each app owns its own route list, rail/sidebar branch and page chrome. The framework does not run the app UI. |
| Roles/teams | Flat capability/permission bundles plus narrow `team` scope | No hierarchical teams, manager/member/consumer relations, universal resource ownership or context-aware evaluation. |
| UI projection | `EffectiveAccessService` (`tiny-tickets-effective-access-v1`) | The provisional `UiGatekeeping*`/`access.ui`/`core/gatekeeping.js` layer was removed in #138; effective access now derives from the shared EvaluationContext, policy decisions, method field contracts and query compiler with no role/policy internals. |

The redesign replaces these separate declarations with one **application model**, one **capability/RBAC + context engine** and one **effective-access/query projection**.

## 2. Target architecture

```text
App runtime provider
  ├─ AppModel
  │    ├─ ObjectDefinition tree (roots, children, references, ownership fields)
  │    ├─ MethodDefinition (list/read/create/update/delete/actions)
  │    │    ├─ HTTP mapping + handler binding
  │    │    ├─ capability + scope/ownership/context/role-slot rules
  │    │    ├─ query contract (filters/sort/search/scope/expands)
  │    │    ├─ input form/schema + output projection/fields
  │    │    └─ UI action metadata + audit/event/approval hooks
  │    └─ ScreenDefinition/custom slots (forms, templates/page descriptors, components)
  ├─ App-owned role pack/capability mapping + contextual role-slot definitions/hooks
  ├─ Context provider contributions (project/drawer/service/queue/state/etc.)
  └─ Storage/lifecycle/transfer/provider operations/events/settings (existing contracts)

Kernel
  ├─ validates AppModel/capability/role-pack/context/role-slot descriptors at composition
  ├─ compiles routes, query contracts, OpenAPI and UI screen/navigation model
  ├─ builds EvaluationContext and evaluates capabilities/scopes/relationships/attributes/hooks
  ├─ compiles relationship/attribute predicates into scoped queries and obligation/field results
  ├─ caches resolved grants/relations/object decisions/screen contracts with versioned invalidation
  ├─ exposes one context-aware effective-access/query projection
  ├─ dispatches object methods through one scoped query/field/authorization runtime
  └─ renders framework shell, app/object tree navigation, list/detail/form screens and actions

Browser
  └─ generic runtime consumes compiled AppModel + context-aware effective access;
     custom components run only in declared screen slots/regions
```

The framework runs apps. Apps provide domain objects, methods, capabilities, role packs, context providers, domain hooks and custom components — not app shells, sidebars, route lists, permission matrices or UI gatekeeping metadata.

## 3. Application model (single source of truth)

### 3.1 ObjectDefinition and ObjectTree

An app declares namespaced object types and their tree position:

- identity: `id` (`<app>.<object>`), labels/descriptions, icon, plural/child conventions;
- tree: optional `parent`, ordered `children`/roots, root-switcher context resolver where a workspace has multiple root contexts (projects, drawers, teams);
- storage/scope: tenant-scoped or platform-scoped, declared ownership fields (`ownerId`, `ownerTeamId`), sharing/consumption rules, archive/delete lifecycle;
- representation: form names for create/edit/filter, output projection/field redaction, version field/id/tenant field conventions;
- navigation: tree placement and ordering; landing/default object hint references an object/screen, not a browser URL.

Dynamic trees (project tree, drawer tree, team/workspace switcher) are produced by declared tree-root resolvers and generic tree components.

### 3.2 MethodDefinition

Every endpoint is an object method. A method declares:

- `operation` (`list`, `read`, `create`, `update`, `delete`, action names) and capability/scope requirements;
- HTTP mapping (verb/path; defaults may preserve existing API URLs during porting);
- handler binding: generic scoped CRUD/query handler or named app service callback for custom actions;
- query contract for collections: allowed filters/operators/sources, search fields, sort fields, defaults/limits, allowed scope selectors (`tenant`, `team`, `team_subtree`, `owner`, `consuming_team`, app-registered scopes), allowed expands;
- input/output contract: form/schema reference, write allowlist, output transformer, field facets/redaction;
- context requirements: registered context providers needed for evaluation and role-slot/workflow/time/environment checks;
- lifecycle/side effects: audit action, domain event, approval parent/requirements, read-only class, idempotency/version rules;
- UI action metadata: label/icon/tone, placement (row/detail/global/bulk), confirmation/form modal; visibility comes from effective access.

### 3.3 ScreenDefinition and templates/forms

Screens compile from object/method metadata plus existing data-driven UI assets:

- `config/forms/*.json` supplies inputs; `FormRenderer` remains the field renderer;
- page descriptors/templates supply standard layouts where needed;
- object tree + method UI metadata supplies navigation, action buttons and default list/detail bindings;
- custom screens/regions are explicit slots registered against a screen/object. Custom components own their domain interaction; the framework owns shell, navigation, route registration, context resolution, effective access and query/action contracts.

Ported apps must not keep a separate JS route table, sidebar branch or page-shell metadata list.

### 3.4 Startup validation matrix

Composition fails if any model breaks these invariants:

- every object belongs to one app namespace and has a valid capability/ownership descriptor;
- every method has auth/capability rules, handler binding, query/input contract and UI/action policy where applicable;
- every route maps to exactly one method or explicit `public`/`auth`/provider classification;
- every object/method references existing forms/templates/policies/capabilities/context providers;
- generated route policy, OpenAPI, UI model and query contracts agree with the same model (no post-hoc drift catalog).
- every app has no remaining legacy module/frontend route/sidebar/page/UI-gatekeeping source.

### 3.5 Implemented AppModel contract schema (#133)

The kernel model contracts live under `src/Model/` with contributor interface `src/Contracts/AppModelContributorInterface.php` and registry/validator `src/Services/AppModelRegistry.php` (`AppModelRegistry` is composed on `App` as `$app->appModels`; `AppRuntimeProviderInterface` implementations may implement `AppModelContributorInterface::appModel()`). Schema id: `tiny-tickets-app-model-v1`, schema version `1`.

Top-level `AppModelDefinition` keys: `appId`, `schemaVersion`, `modelVersion`, `objects`, `routes`, `capabilities`, `rolePacks`, `roleSlots`, `contextProviders`, `attributes`, `relations`, `relationResolvers`, `screens`, `metadata`.

- `ObjectDefinition`: namespaced id `app:<appId>:<name>`, label/description/icon, `parent`/`children` tree links, `scope` (`tenant`/`platform`), declared typed `fields` (must include `id`), `ownershipFields` (subset of fields), forms (`create`/`edit`/`filter` references to `FormRegistry`), storage/lifecycle/navigation metadata, and `methods`.
- `MethodDefinition`: operation, HTTP verb/path, handler binding, capability, allowed scope kinds, ownership fields, optional `policy` reference to an existing authorization policy object/operation, `query` (`QueryContractDefinition` filters/operators/search/sorts/default sort/order/limits/scope kinds/expands), input form/fields, output fields/redaction, bounded `conditions` (`PolicyCondition`), `obligations` (`PolicyObligation`), versioned `dependencies` (`DependencyDefinition`), audit/domain-event/approval metadata and UI action metadata.
- `RouteDefinition`: explicit non-object-method endpoint with unique id, GET/POST/PUT/PATCH/DELETE verb, path, handler and classification `public`/`auth`/`provider`; method routes are classified `method` and every route must be unique/classified.
- `CapabilityDefinition`: namespaced capability id/label/description, optional object+operation binding, source declared/generated, scope/actor kinds. No core domain role taxonomy.
- `RolePackDefinition`/`RoleDefinition`: app-owned versioned role packs (version required) with role capabilities, allowed scopes, allowed actor kinds (`user`/`service_account`/`delegated_app`/`actorless_provider`), object hints and metadata; IDs namespaced under the app.
- `RoleSlotDefinition`: app-owned contextual accountability slot (objectType, allowed principal kinds, min/max occupants, incompatibleWith roles/slots, decisionRights capabilities, delegable) for PRINCE2/ITIL-style extensions.
- `AttributeDefinition`: typed attribute id/label/namespace (`subject`/`team`/`resource`/`action`/`environment`/`workflow`/`time`/`role_slot`), type, source, optional object/relation and enum values.
- `RelationDefinition` + `relationResolvers`: canonical resolver declaration, from/to endpoints (object or principal/team/user), scopeKind, traversal (`direct`/`subtree`/`inherited`) and bounded maxDepth; relations are projections over canonical domain records, never a parallel tuple store.
- `ContextProviderDefinition`: provider id/source and declared attributes/relations it supplies.
- `ScreenDefinition`/`ScreenSlotDefinition`: object-bound screen kind (`list`/`detail`/`create`/`edit`/`action`/`custom`), form/template references and custom region/component slots.
- `PolicyCondition` (bounded all/any/not/attribute/relation AST), `PolicyObligation` (standard redact/write-deny/approval/four-eyes/read-only/audit/actor-kind/deny obligations) and `PolicyDecisionResult` (allowed/reason/obligations/dependencies/policyVersion/rolePackVersion/contextFingerprint) define the evaluation/caching contract used by #134–#152.

Startup validation is atomic and fails deterministically on schema/version/namespace/duplicate object/route/capability/role/attribute/relation/provider/screen IDs, unknown forms/templates, undeclared ownership/query/input/output/obligation fields, invalid/missing object parents/children/cycles, unknown capabilities/policy object-ops/attributes/relations/resolvers/context refs, invalid route classifications and unknown scope/actor kinds. Tests include a Skywriter-shaped synthetic fixture (platform+tenant site→cluster→host→VM tree, team owner/consumer relations, role pack/slot, attributes/conditions/obligations/dependencies, query contract, screens/custom slots, method/public/provider routes) plus an invalid-descriptor/atomicity matrix.

### 3.6 Implemented capability registry, role packs and scoped RBAC (#134)

The core capability catalogue lives in `config/itsm/capabilities.json` with eight framework families (object/query, ownership/sharing, approval/workflow, team/organisation, access administration, settings/configuration, audit/reporting and automation/API/provider gates) and small core descriptors (`core.object.read/list/create/update/delete/export/import`, `core.ownership.share/transfer/consume/grant`, `core.workflow.request/approve/reject/delegate`, `core.team.manage/members.manage/manager.assign`, `core.role.assign/delegate`, `core.access_grant.manage`, `core.settings.read/manage`, `core.audit.view`, `core.report.view`, `core.automation.run`, `core.token.issue`, `core.provider.call`). `CapabilityRegistry` validates capability ids, families, scope kinds, actor kinds, attribute/relation predicates, aliases/composites (`implies`) and implication cycles, and expands effective capabilities deterministically. `AppModelRegistry` atomically contributes app capabilities and role packs; app capabilities must be namespaced under `app:<appId>:`, may alias/compose only declared capabilities and cannot grant undeclared ids. `RolePackRegistry` validates versioned app-owned role packs/roles (capabilities, allowed scopes, allowed actor kinds, object hints) and optional app role-resolver hooks (`CapabilityRoleResolverInterface`) whose output is rejected on undeclared capabilities or any capability outside the role's declared ceiling.

`CapabilityAssignmentDTO` models `principal + role + scope + validity` (optional pinned role-pack version) for `user`, `service_account`, `delegated_app` and `actorless_provider` principals. `CapabilityRbacService` exposes fail-closed `evaluate`, `allows` and `effectiveCapabilities` over one engine: capability existence, token-ability ceilings, capability actor/scope kinds, tenant match, validity window, role existence and pack version, role actor-kind/allowed-scope ceilings, assignment/capability/context scope matching (no tenant/platform/team widening), resolver ceiling validation, composite expansion, standard obligations and versioned dependency metadata (`principal`, `role`, `role_pack`, `context`, `time`, `policy`). `PolicyDecisionResult` carries allowed/reason/obligations/dependencies/policyVersion/rolePackVersion/contextFingerprint/metadata for later caching. `CapabilityAssignmentService` validates and pins assignment writes and emits invalidation signals with dependency versions for #152. The new capability runtime never falls back to legacy flat `roles.json`/`permissions.json` permission arrays. Tests cover users, service accounts/bots, delegated apps, actorless provider credentials, composite aliases, scope isolation/no widening, validity expiry, token ceilings, stale role packs, resolver-ceiling rejection and assignment write/revoke signals.

### 3.7 Implemented shared team hierarchy, ownership and bounded relation resolvers (#135)

Shared kernel teams/groups (`GroupDTO`, `JsonGroupRepository`, `GroupService`, `GroupTransformer`, `/api/groups`, shared `team` form) now carry data-driven `kind` from `config/itsm/lists.json` `team_kinds` (customizable through tenant data administration), optional `parentId`, `managerIds` and `deputyIds`. Validation rejects unknown kinds, self-parent/cyclic hierarchies, cross-tenant/inactive parents, missing/inactive/service-account managers or deputies and manager/deputy overlap; partial updates preserve unspecified hierarchy fields. `TeamHierarchyService` + `TeamContextDTO` resolve active memberships, direct manager/deputy teams, managed subtree, active-team context and bounded cycle-safe ancestors/descendants. `evaluationContext` produces target-aware scope sets (`teamIds`, `team_subtreeIds`, `ownerIds`, `consuming_teamIds`) and replaces caller-supplied owner/consuming values so base context cannot spoof or widen team/ownership scope. `OwnershipService` implements universal `ownerId`/`ownerTeamId`/`sharedWith` predicates over `ResourceOwnership`: resource owner and owning-team manager/deputy manage/share/transfer; owning-team members consume; explicitly shared consuming teams consume only allowed capabilities; consuming teams never manage/transfer; parent oversight requires declared `team_subtree` handling and sibling/tenant/platform scopes never widen. `ObjectDefinition` documents standard ownership fields (`ownerId`, `ownerTeamId`, `sharedWith`); `ScopedResourceDefinition`/`ScopedResourceService` support standard plus app-registerable custom scope kinds, relation scope projections (`scopeRelations`), ownership/consuming query filters and legacy team/project/queue/CI/drawer scope assignments.

`RelationResolverInterface`/`RelationResolverContributorInterface`, `RelationResolverRegistry` and `RelationResolverService` project canonical relationships (team members/managers/deputies/parent/subtree, resource owner/ownerTeam, shared/consuming teams, ACL grants via `AccessGrantRepositoryInterface`, role-slot records plus bounded app resolvers) with `maxDepth <= 10`, inherited traversal cycle guards, deterministic forward/reverse caching, materialized reverse indexes and tenant/epoch invalidation signals. Canonical group/team, user-membership and access-grant writes emit invalidation signals; runtime providers can contribute app resolvers for AppModel relations and startup validates resolver bindings. Tenant export/clone/delete remaps team parent/manager/deputy ids through group/user maps and purges hierarchy data. Offline conversion/backfill of persisted role assignments, team hierarchy fields and ownership metadata is implemented in #140 (`bin/migrate-framework-model`); current repositories read only the migrated generation. Tests cover hierarchy validation, manager/member/deputy contexts, parent oversight/sibling isolation, ownership and consuming predicates, capability RBAC context, standard/app relation resolvers, restrict-only overrides, scoped query filtering, cache invalidation events and clone/delete remapping.

### 3.8 Implemented offline migration tooling for framework persisted formats (#140)

`php bin/migrate-framework-model [--data-dir=DIR] [--sqlite=FILE] [--tenant=ID] [--dry-run] [--json] [--describe]` (via `FrameworkModelMigrationService`) rewrites existing installations to the current framework generation offline, idempotently and with all-or-nothing validation before any write. It supports per-tenant JSON/SQLite/PostgreSQL volumes through `TenantStorageRouter` (`StorageInterface`) plus direct `--sqlite`/`--data-dir` fixtures.

- **Roles/assignments (`secrets.json`):** canonical `assignments: [{role, scopeType, scopeId}]` with derived `roles` replace legacy `roles`/`role` shorthands; `role` is removed. Built-in `config/itsm/framework-migrations.json` maps retired pre-namespacing role ids and permission strings (plus the Governance privacy move); providers contribute app-specific `roleMappings`/`permissionMappings` via `FrameworkMigrationContributorInterface`, including splitting a legacy role into multiple app-owned capability role ids. Token `abilities`, `directoryRoleKeys`, `tenant_directories.json` (`defaultRole`/`roleMappings`) and `auth_config.json` OIDC/identity-federation mappings are mapped and validated against the current role/permission catalog and assignable non-admin role set.
- **Validation:** duplicate/missing ids, unknown roles/abilities, master/platform account rules, `all_tenants`/`admin_area`/platform-scope constraints, tenant/queue/team/CI/project/drawer reference existence and cross-tenant references are accumulated and reported before any write; the process exits non-zero and leaves all documents untouched.
- **Teams (`groups.json`):** backfills `kind` (validated against base/tenant `team_kinds`), nullable `parentId`, `managerIds` and `deputyIds`, and validates same-tenant parents/users, active parents/person managers/deputies, manager/deputy overlap, parent cycles, duplicate ids and user `groupIds`/team/queue scope references.
- **Ownership/team fields:** app providers declare `frameworkMigration().ownershipDocuments` (`file`, optional `appId`, `scope` tenant/platform, `collection`, field source/kind user/team/shares rules and optional legacy `removeFields`). The migration normalizes `ownerId`, `ownerTeamId` and canonical `sharedWith` entries (`{teamId, capabilities}`) with same-tenant references. Sale Sail (#141) now declares standard `ownerTeamId`/`sharedWith` from legacy `teamId` and removes `teamId`; Work Plaza (#142) adds canonical `ownerId` from `userId` plus `ownerTeamId`/`sharedWith` to product inventory; Skywriter (#143) adds canonical `ownerId` from `createdBy` plus `ownerTeamId`/`sharedWith` to tenant compute/storage/network workload documents (`skywriter_vms.json`, `skywriter_volumes.json`, `skywriter_snapshots.json`, `skywriter_quotas.json`, `skywriter_network_acls.json`, `skywriter_vm_specs.json`, `skywriter_vm_pools.json`, `skywriter_isos.json`, `skywriter_guest_images.json`, `skywriter_templates.json`); Doc Drawer retains its legacy field until its port. Per-app migrations in port issues can declare more documents or invoke the service.
- **Safety/runtime contract:** existing repositories/DTOs read only current generation (`UserDTO::fromArray`, `GroupDTO::fromArray` and `ResourceOwnership` reject/support only canonical fields; legacy files require the migration) and no runtime fallback aliases are added. Dry-run/tenant-filtered runs report exact counts and write nothing; second runs are byte-idempotent; write failures roll back already-applied documents and fail loudly (`--json` summary on stdout, structured error on stderr). Tests cover JSON/SQLite, declarations, dry-run/idempotence, validation failures and rollback.

## 4. Capability RBAC, app-owned roles and principals

### 4.1 Split of ownership

**Framework owns:**

- the capability registry and capability descriptor validation;
- core capability families for framework-level concerns;
- scoped role assignments (`principal + role + scope + validity`) and standard scopes/relationships;
- evaluation of capabilities + scope/ownership/team/context predicates;
- policy/constraint/role-slot/context extension contracts;
- one effective-access/query projection.

**Apps own:**

- their role catalogues and names (ITIL/ITSM practice roles, PRINCE2/project roles, sales roles, bot roles, etc.);
- capability-to-role mapping for their app capabilities;
- app role-pack metadata (allowed scopes/actor kinds/object hints);
- app-specific role slots/resolvers (PRINCE2 board roles, ITIL service/practice ownership, etc.);
- domain constraints, approval/four-eyes rules and role-assignment UX.

The kernel contains no ITIL/PRINCE2/sales role ontology and no universal world of roles.

### 4.2 Core capability families

Object capabilities are generated from AppModel methods under the app namespace (`app:<appId>:<object>.<operation>`). Core defines only a small common vocabulary for framework concerns:

| Family | Examples | Notes |
| --- | --- | --- |
| Object/query | `read`, `list`, `create`, `update`, `delete`, custom actions | Generated from method definitions; apps may declare controlled aliases/composites |
| Ownership/sharing | `share`, `grant_access`, `transfer_owner`, `consume` | Core semantics; app object policy decides use |
| Approval/workflow | `request`, `approve`, `reject`, `delegate` | Shared workflow primitives; context determines applicability |
| Team/organisation | `team.manage`, `team.members.manage`, `team.manager.assign` | Core team model |
| Access administration | `role.assign`, `role.delegate`, `access_grant.manage` | Core only; strictly scoped |
| Settings/configuration | `settings.read`, `settings.manage` | Core app setting contract |
| Audit/reporting | `audit.view`, `report.view`, `export` | Object/framework methods |
| Automation/API | `automation.run`, `token.issue`, `provider.call` | Core principal/token rules + app operation policy |

Apps cannot grant undeclared capabilities or widen token/grant ceilings.

### 4.3 Role and assignment JSON

Role definition (app-owned pack):

```json
{
  "id": "app:skywriter:role_pack.operations",
  "label": "Skywriter operations",
  "version": "2026.12",
  "roles": [
    {
      "id": "app:skywriter:vm_operator",
      "label": "Virtual machine operator",
      "capabilities": [
        "app:skywriter:virtual_machine.read",
        "app:skywriter:virtual_machine.start",
        "app:skywriter:virtual_machine.stop",
        "app:skywriter:virtual_machine.console"
      ],
      "allowedScopes": ["team", "owner", "consuming_team"],
      "allowedActorKinds": ["user", "service_account"],
      "objectHints": { "primary": "app:skywriter:virtual_machine" }
    }
  ]
}
```

Assignment (also accepts a `scope` object with `type`/`id` on input):

```json
{
  "principalId": "usr_123",
  "principalKind": "user",
  "roleId": "app:skywriter:vm_operator",
  "scopeType": "team",
  "scopeId": "grp_netops",
  "tenantId": "ten_demo",
  "validFrom": "2026-12-28T00:00:00Z",
  "validUntil": null,
  "rolePackVersion": "2026.12"
}
```

Roles contain no routes, menus, views or policy implementations. Landing and navigation derive from effective access, object hints and the app tree.

### 4.4 Principal kinds (human and automation)

Every principal is one of:

- **human user** — interactive login/MFA, team membership, accountable roles/approvals;
- **API-only service account/bot** — no interactive UI navigation by default; capabilities + scoped assignments + token ability ceiling; accountable owner/team; audit attribution;
- **delegated app/agent** — acts on behalf of a user/tenant with grant/audience/scope subset; both app and on-behalf-of actor are audited;
- **actorless provider credential** — allowlisted provider operations only, tenant grant + scope limited, no tenant user row; user-owned writes/approvals reject it.

Role packs, role slots and methods declare allowed actor kinds. Governance/approval slots can require human actors; bots cannot become PRINCE2 board members or approve their own actions unless an app policy explicitly permits service actors. Bots belong to an accountable owner/team and can be team-owned automation consumers without becoming tenant managers.

## 5. Shared team hierarchy, ownership and sharing

Tenant is isolation, not an organisational department. Shared kernel teams/groups (`groups.json`) are extended, never duplicated:

- data-driven `kind` (department, division, team, squad, practice, on-call rota, project team, etc.);
- `parentId` hierarchy with cycle/scope validation;
- manager(s), deputies, members and optional multi-team membership for matrix organisations;
- explicit non-widening rule: child-team manager never manages siblings/parents; parent oversight only via declared `team_subtree` capability/scope; platform/tenant authority stays separate.

Resources declare `ownerId` / `ownerTeamId` and optional sharing/consumption grants. Standard relations:

| Relation | Typical authority |
| --- | --- |
| Owning-team manager / resource owner | Manage/update/delete/share within tenant + method policy; team/approval duties where app policy assigns them |
| Owning-team member | Consume/use resources owned by/team-shared with the team, limited to method capabilities |
| Consuming-team member | Only explicitly shared consumption capabilities; no ownership transfer unless granted |
| Tenant administrator | Administrative oversight explicitly granted by policy; not automatic operational owner |
| Platform operator/administrator | Platform fleet/control-plane authority only; tenant data only via explicit grant/tenant role |
| Approver/role-slot holder | Decision authority only in matching object/workspace/workflow context; no implicit mutation rights |

Collection methods declare allowed query scopes (`tenant`, `team`, `team_subtree`, `owner`, `consuming_team`, app scopes). List/count/search/export/detail all enforce the same predicates; hidden rows never leak via counts or filters. Public sharing/consumption adds a team to a resource's `sharedWith` with capability ceilings; app policy can require extra constraints.

## 6. Context awareness (first-class)

Context is not implicit in scopes. Every decision is `can(principal, capability, evaluationContext)` (and query/field compilation uses the same context). Context dimensions:

| Dimension | Examples |
| --- | --- |
| Actor | principal id/kind, active tenant, teams + member/manager/deputy relations, on-behalf-of actor, token abilities/audience/grant scopes, step-up/MFA state |
| Organisation | active team/workspace, team subtree, resource owner/ownerTeam, consuming/shared teams |
| App/workspace | enabled app, active app object tree root, active project/drawer/service/queue/workspace, parent object chain |
| Target object | object type/id, parent/children, ownership/assignment, state/lifecycle/version, classification, config/custom fields, open incidents/approval state/maintenance state |
| Operation | method/action (`list`, `read`, `start`, `approve`, `export`), query filters/sorts/search, requested fields, bulk/selection inputs |
| Workflow/decision | approval step, role slot, requester vs approver, four-eyes/self-approval, PRINCE2 stage/tolerance/exception, ITIL incident/change/service state, delegation/on-call/validity window |
| UI/screen | active screen/region, object/list context, selected tab, team/project switcher, action placement |
| Environment | read-only deployment, tenant feature flags/app enablement, provider feature availability, time/timezone, maintenance window |

### 6.1 EvaluationContext and providers

- Kernel defines a versioned `EvaluationContext` envelope and standard context providers (tenant, principal, teams, app enablement, target object loader, time/environment).
- Apps contribute `ContextProviderInterface` providers for project/drawer/service/queue/resource state/workflow/tolerance/maintenance/role-slot context. Providers are validated, tenant-scoped, deterministic/pure where possible and fail closed.
- Context is resolved in two stages: base request context (principal/tenant/teams/token/grant/app) then target context (object/tree/workspace/workflow/role slot/query/input). Policy hooks see only the validated context and cannot widen authority.
- Audit records an effective context snapshot/fingerprint (tenant, actor/on-behalf, teams/ownership, object ids, workflow/slot/time) without hidden data/secrets.

### 6.2 App role slots and contextual accountability

Apps may define contextual role slots through the kernel extension contract:

```json
{
  "slotId": "project_executive",
  "appliesTo": "app:scope_crepe:project",
  "allowedPrincipalKinds": ["user"],
  "minOccupants": 1,
  "maxOccupants": 1,
  "incompatibleWith": ["project_manager", "team_manager"],
  "decisionRights": ["stage_gate.decide", "tolerance_exception.decide"],
  "delegable": false
}
```

Slot assignments are scoped to the owning object/workspace and evaluated in context. Apps own slot names/semantics (PRINCE2 board/assurance roles, ITIL service/practice ownership, etc.); the kernel enforces eligibility, incompatibilities, validity, actor kind, decision rights and audit. Capabilities say what an actor may do; slots say who is accountable for a particular object/workspace and which decisions they own there.

### 6.3 Bounded relationship and attribute policy semantics (ABAC/ReBAC subset)

Tiny Tickets needs the **semantics** of attribute/context and relationship-aware authorization, not a general-purpose policy platform (no OPA/Cedar/SpiceDB engine, tenant-authored policy DSL/UI, arbitrary tuple graph or simulation studio).

- **Relationships are resolved from canonical domain records.** Standard kernel relation kinds cover team membership/manager/deputy, team parent/subtree, resource owner/ownerTeam, shared/consuming teams, role-slot assignments and ACL grants. App-contributed relation resolvers expose bounded app relations (project inheritance to work items/sprints/ceremonies, drawer/folder/node ACLs, service-to-CI/service dependency closure, PRINCE2 project slots). Relations are projections/indexes over canonical records (teams, ownership fields, project/drawer ACLs, role slots); there is no parallel tuple database that can drift from those records. Traversal is bounded/typed (no arbitrary tenant-defined graph language). Existing `AccessGrantService`, project/drawer ACLs and `ScopedResourceService` are integrated through this contract rather than duplicated.
- **Attributes are typed and declared.** Context providers declare subject/team/resource/action/environment/workflow attributes (state, owner/ownership, requester-vs-staff, actor/token/grant, read-only/feature flags, approval/four-eyes, maintenance/tolerance/validity windows, etc.). Common repeated conditions can be expressed declaratively (owner/team match, state, scope, actor kind, read-only, membership/relation) and used by validation/query/cache; complex or domain-specific constraints remain registered PHP hooks that declare the attributes/relations they consume. Hooks cannot widen tenant/scope/token/grant authority.
- **Decisions carry obligations, not only allow/deny.** Standard obligations come from the same evaluation/field/approval machinery: field redaction/write denial from `FieldAccessService`, require approval/four-eyes from the approval engine, read-only/reject-write, audit/sensitive-access logging, actor-kind restrictions and explicit denial overrides where a policy/domain constraint requires them. No generic obligation scripting engine is added.
- **Query pushdown is mandatory.** Relationship and declarative attribute predicates used by list/count/search/export/detail compile through the scoped query compiler into indexed predicates/approved query filters. App hooks cannot be the only list filter; post-load row filtering is forbidden where it can leak counts or cause unbounded per-row evaluation. Large/high-volume queries use indexed relation/attribute projections/materialized scope sets rather than evaluating every row through the policy engine.
- **Versioned internal policy model.** Capabilities, role packs, relation/attribute definitions and method policy descriptors are versioned snapshots; changes publish new versions and invalidate affected dependents. This is an internal framework contract, not a tenant policy authoring surface.

### 6.4 Implemented EvaluationContext, context providers, role slots and bounded policy evaluation (#136)

`EvaluationContext` (`tiny-tickets-evaluation-context-v1`) is the versioned envelope for actor/principal/token, teams/active team, app/workspace, target object/state/ownership, operation/query/input, workflow/approval/four-eyes/validity, environment/read-only/time and typed `attributes`/`relations`. `EvaluationContextService` resolves it in two stages from registered standard + app providers (`ContextProviderInterface`/`ContextProviderContributorInterface`), calling providers once with fail-closed failure behaviour. Standard providers cover tenant, principal, app enablement, environment/read-only/time, target object loader (`ObjectContextLoaderRegistry`), team/ownership target-aware scopes, operation and workflow; app providers can contribute declared app attributes/relations/object/workflow/environment metadata but cannot override actor/tenant/team/scope or protected object/workflow/environment authority. Provider outputs are validated against `ContextProviderRegistry` declarations, typed `AttributeRegistry` definitions (`config/itsm/attributes.json` + AppModel app attributes with namespace/source/type/enum/string_list validation) and tenant checks. `EvaluationContext::fingerprint()` is canonical/deterministic; `auditSnapshot()` persists only IDs/versions/fingerprint via `DomainAuditService` (no raw attribute/object values or secrets).

`PolicyConditionEvaluator` evaluates the bounded `PolicyCondition` AST over typed attributes and relations with context reference operands (`$actor.id`, `$teams.*`, `$object.owner_team_id`, `$workflow.requester_id`, `$environment.now`, ...) for common predicates (owner/team match, state, actor kind, read-only, membership/relation, requester-vs-staff via app attributes, four-eyes, validity/time windows) plus `all`/`any`/`not`; dependencies extract attribute/relation keys. `RoleSlotDefinition` extension adds declarative `eligibility` conditions, `workspaceScope` and `maxDelegationDepth`; `RoleSlotAssignmentDTO` + `RoleSlotService` enforce app-owned contextual slots (PRINCE2-style board approval, ITIL-style service ownership, etc.) with object/workspace/tenant matching, allowed principal kinds, min/max occupants, incompatibilities/separation of duties, delegable/depth bounds, validity windows, four-eyes and slot decision rights/obligations. `PolicyEvaluationService` is the single context-aware evaluation entry point: capability RBAC over `EvaluationContext` (sanitized actor view + target-aware scope sets), conditions, role-slot decision rights, typed `PolicyHookInterface` hooks that declare consumed attributes/relations and can only narrow/add obligations, and standard obligation precedence (`deny`, actor-kind restriction, forced read-only on mutations, write-field denial, four-eyes self-approval, carried redaction/approval/audit obligations) with reason/explanation/dependency metadata. No tenant policy DSL/OPA/Cedar engine is added. Tests cover standard/app providers, typed values, context rejection/spoofing, audit snapshots, declarative conditions/dependencies, PRINCE2/ITIL slot fixtures, occupancy/incompatibility/delegation/validity/four-eyes, hook contracts and obligation precedence.

### 6.5 Implemented generic AppModel method runtime, query/field enforcement and generated route/policy/OpenAPI contracts (#137)

`AppModelMethodRuntime` is the single generic dispatcher for AppModel method routes: `list`, `count`, `read`/`detail`/`get`, `create`, `update`, `delete`, `export`, `bulk` and named custom/callable handlers resolve the `EvaluationContext`, evaluate `PolicyEvaluationService` capability/conditions/role-slot/obligation policy (including token/scope/ownership/team targeting), validate query/input/field facets, enforce read-only/version/idempotency rules, persist via tenant-scoped `AppModelRecordStore`, and emit declared audit/domain-event/notification/approval hooks plus versioned `InvalidationSignalService` dependency bumps (never global flush). Generic query execution through `AppModelQueryCompiler` validates query contracts and compiles scope/assignment/declarative attribute/relation/search predicates into one pushdown plan before sorting, pagination, count and export, so hidden rows/filtered counts/redacted fields cannot leak; same-kind query scopes cannot widen a concrete assignment scope. `AppModelInputValidator` enforces declared fields/system control fields, form required/options rules, typed normalization and field write facets across UI/API/CLI paths; output projection/redaction combines method redaction, obligations and `FieldAccessService` facets, and `require_approval`/shared approval parents plus four-eyes workflow context block mutation until the shared approval engine approves. `EvaluationContextService` derives declared stored AppModel attributes from the current target object so conditions/hooks see typed field values.

`AppModelRouteCompiler` compiles every method and explicit public/auth/provider route once for runtime `Router` registration (with duplicate/collision checks), `RoutePolicyCatalog` metadata/coverage, `bin/openapi.php` extraction/validation and catalog metadata. Explicit provider routes require a delegated app token for the declaring app audience and fail closed on actorless/provider classification mismatches. Tests cover generated route/policy/OpenAPI/coverage parity, capability/scope/ownership denial, query validation/pushdown hidden counts/searches/exports, field redaction and write facets, custom handlers, idempotency replay/conflict, version conflicts, read-only, approval/four-eyes gating, audit/events/notifications, invalidation keys (no `*` key), explicit public/auth/provider token boundaries and tenant cleanup.

## 7. Effective access and query projection

The kernel exposes one versioned context-aware projection (`tiny-tickets-effective-access-v1`) derived from the same `EvaluationContext`, authorization engine, method definitions and query/field compilers as endpoint enforcement. It replaces `access.ui`.

Request context selects the app/workspace/object/screen/operation/active team and optional query intent. Response contains:

- actor context (principal kind, tenant, teams with member/manager/owner relations, active team/workspace, platform admin flag, on-behalf/app context as needed);
- enabled app/object tree with labels, icons, navigation placement, default landing screen;
- per-object method/action decisions (`allowed`, stable denial code where useful; method metadata/labels/confirmation/placement from AppModel);
- per-list query contracts: allowed scopes (including explicit allowed scope values such as team ids/owned/consuming/tenant), filters/operators, search, sorts, pagination bounds, allowed expands;
- field contracts: readable/writable/redacted fields and facets per form/method;
- compiled screen descriptors (list columns/actions, detail sections/forms, custom slot identifiers).

It does not expose role permission matrices, raw policy hook definitions or synthetic decisions. Endpoints recompute/validate every request; projection and enforcement cannot disagree. UI/API clients use only projected decisions/query/field contracts; UI never checks role IDs, permission bundles or reinterprets policy reasons.

### 7.1 Implemented effective-access/query projection (#138)

`EffectiveAccessService` (`GET /api/auth/effective-access`) resolves explicit selectors (`app`, `workspaceId`/`workspaceType`, `objectType`/`objectId`, `screen`, `operation`, `activeTeamId`, scope and optional JSON query/input context) over the shared `EvaluationContext` and `AppModelMethodRuntime::evaluateMethodDecision`, `methodFieldContract` and `AppModelQueryCompiler::describeContract`. It emits `tiny-tickets-effective-access-v1` with actor kind/tenant/teams/active workspace, app/object tree, method and action allow/deny decisions with stable reasons, per-method query filters/search/sorts/scope kinds/scope values/expands plus requested-query validation, field read/write/redact contracts, obligation/approval/four-eyes metadata, screen descriptors/navigation/landing, explicit route decisions and cache/context metadata. It never emits role permission matrices, policy hook definitions, capability/role internals, ACL rows, target values or secrets. `view=shell` returns a lightweight app/screen route index for browser boot; the browser then lazily requests `?app=<id>` for the active app's full method/field/query/action contract and reuses it across same-context routes. Method field contracts use compact readable/writable/redacted/denied-write/projected name arrays over the object-level field schema rather than repeating a full field map per method, and registry snapshot hashes are memoized and invalidated on registration so cache key composition does not rehash catalogues per method.

Projection decisions share the exact AppModel authorizer/field/query paths used by HTTP dispatch; tests compare projection results with actual list/count/detail/create/update/deny/query-validation responses across role/team/ownership, archived/other-team conditions, field redaction/write obligations, context switches and human/service-account/delegated-app/actorless principals. A bounded in-process projection cache keyed by stable context fingerprint + actor/assignment/model/enablement state records dependency versions (`principal`, team, object/type/id, method, query, workflow, relation/attribute/policy keys); cache hits return the same ETag, `If-None-Match` returns 304, context switches miss, and AppModel mutations/version bumps invalidate only affected entries. Resolutions write redacted `effective_access` audit snapshots with hashes/fingerprints only. The provisional `UiGatekeepingContributorInterface`, `UiGatekeepingRegistry`, `UiGatekeepingService`, `SkywriterModule::uiGatekeeping()`, `access.ui`, `core/gatekeeping.js` and their tests/docs are deleted with no fallback; #152 will extend this dependency-tracked contract into the shared resolved-access/query cache.

### 7.1 Resolved-access and query caching with dependency invalidation

Computing full relationship traversal/policy decisions on every request would make effective access, lists and screens too expensive. The kernel must expose a versioned cache contract (not a second source of authority); server enforcement always remains authoritative.

Cache layers:

1. **Request-local memoization** — identity/team/context/object lookups and capability decisions are computed once per request and shared by endpoint dispatch + effective-access/screen compilation.
2. **Versioned base grants** — keyed by tenant + principal + app + policy/role-pack version; invalidated by principal role/assignment/token/user-status changes, role-pack/app-enablement changes.
3. **Resolved relationship/scope sets** — keyed by tenant + subject/team + relation epoch (managed teams/subtree, owned/shared/consuming resource predicates, project/drawer/service/queue scopes); invalidated by team membership/manager/hierarchy, ownership/shared grants, ACLs, role-slot assignments and app relation-resolver changes. Canonical domain writes emit relation/epoch invalidation signals.
4. **Per-object method decisions** — keyed by tenant + subject version + method/capability + object type/id/version/state + relevant relation/context fingerprint + policy version; include obligations/field/action result and dependencies. Invalidated by object update/state/ownership/workflow/approval/tolerance/maintenance changes, related relation/role/context changes, policy/version changes or validity-window expiry. Negative decisions cache with the same dependencies. Dynamic/contextual attributes participate in the key/version or use bounded TTL/next-change expiry.
5. **Effective screen/query contracts** — keyed by tenant + subject + app/workspace/object/screen/team context fingerprint + versions; context switches produce a new key. Query scope sets used by list/count/search/export are cached separately from row results so hidden-row/count safety is preserved.

Dependency/version strategy:

- Cache entries record dependency keys (principal/role-pack version, relation/team/ACL/role-slot versions, object id/version, context fingerprint, policy version, validity expiry).
- Writes invalidate through reverse indexes and scoped version/epoch bumps (principal/team/object/app/tenant), not global scans/flushes; domain methods emit invalidation for ownership/team/state/ACL/role-slot changes. Tests cover flipping principal, team, relation, object, workflow/time and policy versions invalidating the correct entries without over-flushing.
- Time-bound assignments, delegation, on-call, approval expiry, maintenance/tolerance windows and validity windows use `validUntil`/next-change expiry; single-flight prevents cache-miss stampedes. Field redaction/obligations are cached with decisions; keys always partition by tenant and never log sensitive data.
- `AccessCacheInterface` supports a dependency-free default (in-process/request + tenant-shared store/table as appropriate) and shared invalidation/backing for multi-node HA via existing shared control/event plumbing, without adding a new external dependency to core. The cache is optional as an optimization adapter; bypass/disable always yields correct decisions.
- UI may keep/revalidate a cached effective-access projection keyed by context/version; stale UI can at worst show an action the endpoint denies, while mutation/read enforcement always validates current versions and revokes on permission/context changes. Tests ensure revocation/invalidation is visible immediately on the next server check.

### 7.2 Implemented versioned resolved-access/query cache (#152)

`AccessCacheInterface` (`src/Contracts/AccessCacheInterface.php`) defines the tenant-partitioned cache adapter contract; the dependency-free default `InMemoryAccessCache` stores bounded entries with a reverse dependency index, mutable clock for validity/TTL checks and stats. `AccessCacheService` coordinates versioned keys (composition includes policy/capability/role-pack/attribute/AppModel snapshot versions, each registry memoizing its snapshot hash and clearing it on mutation), request-local memoization (`beginRequest`/`endRequest`, cleared by targeted invalidation), layered `remember` calls, TTL/validUntil expiry, optional cache bypass (`setEnabled(false)` always computes authoritatively), Fiber-backed single-flight miss coalescing and shared/remote invalidation through `InvalidationSignalService::addListener`/`receive`.

Cache layers implemented in the runtime:

- `effective_access` — full projection contract keyed by stable context fingerprint + actor/assignment/model/enablement state with principal/team/object/ACL/query/method/policy/role/role-slot/workflow/attribute/relation dependencies and ETag/304 reuse.
- `method_decision` — `AppModelMethodRuntime` per-object/context decisions including allowed/reason/obligations/field/action metadata; negative decisions cached with the same dependencies and expiry capped by assignment `validUntil`.
- `query_scope` — `AppModelQueryCompiler` caches only the pushed-down visible row-ID scope set (tenant/assignment/declared conditions) separately from query filters, search, sorting, count and export; hidden rows never enter the cached scope and query filters always run over the current row data.

Targeted invalidation uses scoped dependency/epoch versions and reverse-index removal, never a global flush: AppModel mutations bump object/state/ownership/ACL/query/method/principal/team/dependency keys; relation resolver invalidations (team/user membership, ownership/sharing, access grants) propagate dependency keys plus `relation:<id>` (and `query:<objectType>` for ACL keys); capability assignment writes/revokes emit principal/role/role-pack/scope signals; workspace app enablement emits `app:<id>` signals; workflow/time/policy/role-slot keys are declared dependencies. `InvalidationSignalService::receive` applies shared/HA signals monotonically without re-emitting the sink, and alternative `AccessCacheInterface` backends can share invalidation. Tests cover tenant partitioning, reverse-index targeted invalidation, expiry/TTL, validUntil cache caps and expired assignments, bypass parity, request memoization shared by endpoint/projection decisions, Fiber single-flight coalescing, shared/remote signal invalidation, query-scope hidden-row/count safety, revocation visibility on the next request, and policy/AppModel snapshot version key changes.

## 8. Framework method/query runtime

Kernel hosts one generic object-method dispatcher:

1. route/verb → MethodDefinition;
2. resolve `EvaluationContext` (base + app providers);
3. evaluate capability + scope/ownership/team/role-slot/context constraints;
4. validate query against QueryContract; execute scoped query/count/search/export/detail;
5. validate input against form/schema, field-write facets, version/read-only/idempotency rules;
6. run generic CRUD/scoped query handler or bound custom service callback;
7. run declared audit/event/notification/approval hooks;
8. return standard payloads/access maps where object-level decisions are dynamic.

`RoutePolicyCatalog`, OpenAPI and route-coverage checks derive from the same method definitions. Unknown/disallowed query keys/fields/scopes fail with standard validation errors.

## 9. Framework-owned UI runtime

The browser runtime is generic and context-aware:

- **Shell and navigation:** the shared authenticated chrome plus app rail/sidebar/breadcrumbs/context switchers render from compiled AppModel + effective-access projection; sidebar entries are real route anchors from projected app navigation groups (no raw object-tree menu or inert nodes), with Doc Drawer/Governance app-specific trees replacing generic navigation. No app-specific module/sidebar switches.
- **Routes:** compiled from AppModel screen/object/route definitions; framework route guards re-fetch and consult effective access for the route/screen context; API enforcement remains authoritative. Legacy per-app `modules/*.js` route lists were deleted in #151.
- **Generic screens:** list/detail/create/edit/action screens compiled from object/method metadata + forms + templates/page descriptors + projection. Lists build only projected columns/filters/sorts/actions and call generic method endpoints; detail screens render projected sections/actions.
- **Context switches:** team/project/drawer/object/screen context lives in URL/state and triggers effective-access re-evaluation; UI does not locally derive context decisions.
- **Custom components:** declared screen/region slots for complex interactions (diagrams, editors, boards, special dashboards). They receive screen/context/action/query helpers and projected access; they do not own shell/nav/route metadata or role rules.
- **Provisional removal:** #138 deleted `UiGatekeepingContributorInterface`, `UiGatekeepingRegistry`, `UiGatekeepingService`, `access.ui`, `core/gatekeeping.js`, `SkywriterModule::uiGatekeeping()` and their tests. The generic UI runtime (#139, `public/assets/js/framework/`) consumes the effective-access projection and registers routes from projected screens; #141–#150 ported all apps and #151 deleted the remaining legacy module/frontend/sidebar/page sources, with no provisional gatekeeping fallback.

### 9.1 Implemented framework-owned UI runtime (#139)

The pre-framework UI baseline (commit `f98aeae`) is captured as a screen/element/functionality tree with endpoint references in [`ui/ui-specification.md`](ui/ui-specification.md) and [`ui/ui-specification.json`](ui/ui-specification.json), checked by `npm run test:ui-spec` for route/endpoint drift. The generic browser runtime lives under `public/assets/js/framework/`: `runtime.js` (`FrameworkRuntime`/`createFrameworkRuntime`), `method-client.js` (projected method/query/action client with pre-request query validation), `effective-access.js` (projection client and URL/context helpers), `slots.js` (custom slot registry) and `index.js`. It reuses the shared authenticated shell chrome from `public/assets/js/ui/shell.js` (old-style app rail, styled sidebar head/primary action/navigation/footer, topbar tenant switcher, notification inbox, user menu with locale/theme/main-app/Data management/Security/Privacy/Sign out, mobile sidebar toggle/backdrop and footer), with navigation rendered only from projected app screen groups as real anchors (no raw AppModel object tree or inert tree nodes; Doc Drawer/Governance custom sidebars replace generic navigation). It registers routes directly from projected screen routes (static routes ordered before `:id` dynamic routes, no app route arrays), bootstraps once from `GET /api/auth/effective-access?view=shell`, lazily loads one app's full projection (`?app=<id>`) for the active app/context and reuses loaded projections across same-context navigation; context switches and explicit refresh re-fetch the projection. Generic screens render from projection + forms only: list (projected readable columns, filters/search/sorts/scope controls, pagination/empty/error/validation/denied states), detail (projected fields/obligations/actions), create/edit (data-driven `FormRenderer` + generic create/update methods), action (obligation badges, read-only/denied state, confirm/run/result) and custom screens/slots. Custom slot components receive a frozen restricted API (`methodClient`, route/object/safe `navigate`/`requestRefresh`/`toast`, projected app/object/screen/method/access/obligations/context, route query as `routeQuery` and projected method query contract as `query`) with no router/store/policy internals and cannot widen server enforcement. Context switches update the URL query and re-evaluate projections; stale menus/actions disappear when the new projection omits them. `app.js` bootstraps the runtime and registers projected screen routes plus only explicit public bootstrap routes; all legacy module/frontend route registries, sidebars and page shells were deleted in #151.

DOM fixture tests (`tests/dom/framework-ui.test.mjs`) exercise a synthetic AppModel projection with no app-specific module code: shell/rail/tree/breadcrumbs/nav, list filtering/query validation/empty/error, detail/redaction/obligations, custom slot restricted context, create/edit/action screens, read-only/denied states, static-vs-dynamic route ordering, team context switching/URL state and cache/version revalidation removing menu/action entries.


### 3.9 Implemented Sale Sail AppModel port (#141)

Sale Sail is the first app ported in place to the framework. `SaleSailAppModel` declares the Sale Sail objects (lead, opportunity, offer, company, contact, activity, campaign, mail thread, mail message, report, cold-calling queue, mail settings, onboarding task and agent/inbound routes), methods/actions, queries, screens/custom slots, capabilities, app-owned role pack `app:sale_sail:role_pack.core` (sales rep, sales manager, inbound agent, mail agent and derived non-assignable tenant admin), typed attributes/relations and `SaleSailContextProvider` manager/member/owner/shared-team context. `SaleSailAppProvider` binds generated methods and explicit auth routes to the existing Sale Sail services, contributes metadata and framework migration statements, and `FrameworkCapabilityAssignmentResolver` maps persisted role assignments plus role-pack metadata (`capabilityRoleMappings`) into scoped capability assignments. Persisted ownership uses canonical `ownerId`/`ownerTeamId`/`sharedWith`; `SaleSailAppProvider::frameworkMigration()` converts and removes legacy `teamId`, and tenant transfer/clone remaps `ownerTeamId` and `sharedWith` team ids. The legacy `SaleSailModule`, `SaleSailController`, `SaleSailPolicies::policy()` descriptors, frontend `modules/sale-sail.js`/`pages/sale-sail.js`/`pages/sale-sail-mail-settings.js`, Sale Sail sidebar branch and legacy route-policy dependency were deleted with no compatibility adapter. Framework generic list/detail/create/edit/action screens render Sale Sail metadata; bespoke overview, workspace, approvals, mailbox, mail-settings, cold-calling, follow-up, customer and report widgets register as restricted custom slots in `public/assets/js/ui/sale-sail-slots.js`. PHP/DOM tests cover the AppModel HTTP runtime, role-pack scoped assignments (tenant/team/owner/consuming), manager/team boundaries, four-eyes offers, mail sharing, read-only, tenant isolation, transfer/clone/delete, effective-access parity and projected screens/custom slots.


### 3.10 Implemented Work Plaza AppModel port (#142)

Work Plaza is the second app ported in place. `WorkPlazaAppModel` declares overview, catalogue offering/category/CI reference projections, product/subscription inventory, service-request portal projections, approval inbox/decisions, incidents, feedback and help objects, methods/queries/screens/custom slots, capabilities, the app-owned `app:work_plaza:role_pack.core` role pack (portal viewer, portal requester, portal approver, product manager, offering owner and derived non-assignable tenant admin), typed attributes/relations and portal context declarations. `WorkPlazaContextProvider` supplies active catalogue/category/offering/workspace/requester/approval-step and product ownership/team context. `WorkPlazaAppProvider` binds AppModel methods to the existing `WorkPlazaService`/`WorkPlazaInventoryService` provider boundary (preserving `WorkPlazaApiClientInterface`, portal provider operations and tenant grant/scope enforcement) and contributes framework ownership migration for `work_plaza_products.json` (`ownerId`/`ownerTeamId`/`sharedWith`). `FrameworkCapabilityAssignmentResolver` now supports app-scoped role-pack mappings and default portal roles without cross-app wildcard leakage, and product-manager roles enforce tenant/team/owner/consuming scope in both Model decisions and inventory services.

The legacy `WorkPlazaModule`, `WorkPlazaController`, `WorkPlazaPolicies::policy()` descriptors, frontend `modules/work-plaza.js`/`pages/work-plaza.js`, Work Plaza sidebar branch and Work Plaza dataSource convenience calls were deleted with no compatibility adapter. Framework-projected screens render the portal through restricted custom slots in `public/assets/js/ui/work-plaza-slots.js`; `/plaza/admin/products` uses a generic framework list screen with a `manage_list` method. The framework slot API separates route query (`routeQuery`) from the projected method query contract, generic list screens honor the screen operation, and effective-access projection handles provider-backed target objects that are not stored in `AppModelRecordStore`. PHP/DOM tests cover role-pack portal roles/mappings, team/owner/consuming product scopes, own-scoped requests/products/incidents, self-approval four-eyes, dynamic CI/request forms, generic list and custom slots, effective-access parity, isolated providers, read-only, export/clone and deletion.


### 3.11 Implemented Skywriter fleet/compute/resource AppModel port (#143)

Skywriter's fleet, compute and resource surfaces are now declared by `SkywriterAppModel` and bound by `SkywriterAppProvider` to the existing Skywriter services/provider boundary. The model declares overview, sites and site snapshots, site cells, clusters, KVM hosts, host images/configurations, storage clusters/pools, fabric profiles, networks/subnets, volumes/snapshots, quotas, IP allocations, network ACLs, VM specs/pools/templates/ISOs, guest images, virtual machines, console sessions and CMDB links with methods/queries/screens/navigation/custom slots, typed attributes/relations and `SkywriterContextProvider` platform/tenant/workspace/site/host/workload ownership context. The app-owned `app:skywriter:role_pack.core` role pack replaces the legacy config role definitions with platform administrator/operator, site/tenant operator, team manager/consumer, viewer, approver, billing admin/approver, provider agent and derived non-assignable tenant admin roles using tenant/team/owner/consuming and platform scopes; `FrameworkCapabilityAssignmentResolver` projects platform-scoped assignments for tenant-context capability checks while service constraints still enforce platform authority.

Tenant compute/storage/network workload DTOs now persist canonical `ownerId`/`ownerTeamId`/`sharedWith` ownership (offline `bin/migrate-framework-model` declaration, transfer/clone team/user remapping and team-manager/team-consumer ownership filtering in services). Legacy fleet/resource routes were removed from `SkywriterModule` and the frontend module/sidebar; framework-projected list/detail/generic screens and restricted custom slots in `public/assets/js/ui/skywriter-slots.js` (with `skywriter-data.js` routing slot calls through the projected method client and generic list rows/items compatibility) render the ported surfaces. Operations/plans/usage/billing/recovery/upgrades/healing/alerts/audit/secrets/enrollment/settings were completed in the #144 port (§3.12), which removed the remaining Skywriter route/page/sidebar metadata. PHP/DOM tests cover AppModel HTTP runtime parity, role-pack scopes, team/owner/consuming visibility, effective-access projection, generic list and custom slots, ownership migration, read-only/isolation/lifecycle boundaries.

## 10. Isolation and extensibility invariants

1. **Kernel has no app, role or object switchboards.** No `if ($app === 'skywriter')`, no app-specific sidebar functions in core, no hardcoded role/view matrix in PHP/JS.
2. **App boundaries.** Objects/methods/routes/forms/templates/storage/provider operations are app-namespaced. Cross-app data access goes through declared provider operations/grants only, never another app's repositories.
3. **Tenant isolation first, then relationship/context scope.** Every query/mutation starts tenant-scoped; platform objects live platform-scoped; team/owner/consumer/role-slot/context scopes narrow, never widen tenant/platform authority.
4. **Metadata is validated, not trusted.** Schema-versioned AppModel/capability/role-pack/context/role-slot descriptors fail composition on missing forms/templates/routes/policies/ownership/query/context refs. Same model generates endpoints, UI model, access projection, OpenAPI and drift tests.
5. **Data-driven config.** Controlled vocabularies in config/forms/lists; labels/i18n keys localizable; roles/capabilities app-owned config data, not core hardcoded names.
6. **Remote/standalone apps use the same contract.** AppModel/effective-access/provider operation contracts are versioned and accessible to standalone clients; no session internals required.
7. **Lifecycle from day one.** Ownership/team changes declare export/clone/remap, cascade deletion, archive/privacy, audit and offline migration scripts where persisted formats change; runtime readers never read old formats. External feeds/workers/SMTP/runtime stay external.
8. **Custom UI is bounded.** Custom components may replace a screen region/workspace; they cannot bypass framework shell/navigation/route/effective-access or server query/authorization enforcement.

## 11. Step-based implementation milestone (milestone 17, #133–#152)

No step adds compatibility/legacy adapters or a permanent parallel source. Breaking intermediate states are expected; only the framework steps are sequenced before app ports, and the milestone closes only when all apps are ported and tests pass.


### 3.12 Implemented Skywriter operations/administration AppModel port (#144)

Skywriter's complete remaining surface is now declared by `SkywriterAppModel` and bound internally by `SkywriterAppProvider` to the existing Skywriter services/provider boundary: operations, observations, leases, plans/step previews and approvals, usage rollups, rate cards, billing accounts, invoice drafts and showback reports, backup/replication policies, restore points, recovery plans/runs, rollout/upgrade previews and actions, healing status/policies/actions, alert rules/alerts/health, audit log, secret references, enrollment/identity credentials/console signing key/readiness, control plane, provider health/capabilities, settings and explicit actorless provider callback routes (`/api/skywriter/provider/{observed,operations,plans,usage,heartbeat}` classified `provider`). The model now declares 56 objects/302 method routes plus five provider routes, 67 screens (fleet/resources/operations navigation groups and restricted custom slots for all rich screens), queries/fields/actions and app-owned capability/role-pack mappings.

The legacy `SkywriterModule`, Skywriter route-policy descriptors (`SkywriterPolicies::policy()`), config role/permission entries, frontend `modules/skywriter.js` route table, `pages/skywriter*.js` page shells, legacy sidebar branch and Skywriter `dataSource` convenience methods were deleted with no compatibility adapter. `SkywriterPolicies` is now the direct service-layer capability/scope constraint map (`can`/`accessMap`) used by all Skywriter services, preserving platform fleet, billing/approval four-eyes, recovery fencing, observability, enrollment and redaction constraints while reading app-owned role-pack capabilities. `SkywriterAppProvider` contributes auth metadata, provider callback routes and method bindings through the thin `SkywriterController` facade (no route registration). Custom slots in `public/assets/js/ui/skywriter-slots.js` mount the moved rich screen components (`ui/skywriter-screens.js`, `ui/skywriter-billing-screen.js`, `ui/skywriter-settings-screen.js`) and route every call through `skywriter-data.js`'s projected method client; generic framework screens cover template/CRUD lists. PHP tests cover the full model, generated HTTP runtime/effective-access projection, role-pack capability/scope decisions, direct policy parity and provider callback routes; DOM tests drive operations/billing/settings slots and generic screens through projected methods while retaining the existing UI coverage.


### 3.13 Implemented Scope Crepe projects/ceremonies/PRINCE2 AppModel port (#145)

Scope Crepe is now declared by `ScopeCrepeAppModel` and bound by `ScopeCrepeAppProvider` to the existing project/delivery/PRINCE2 services. The model declares 12 objects (`project`, `roadmap`, `portfolio_report`, `work_item`, `sprint`, `standup`, `ceremony`, `ceremony_record`, `prince2_governance`, `prince2_product`, `prince2_register`, `prince2_decision`), 48 method routes, 22 screens/custom slots, queries/fields/actions, typed attributes/relations and the app-owned `app:scope_crepe:role_pack.core` role pack (project manager/product owner/coordinator/member plus derived non-assignable tenant administrator mapped from core administrator roles via `capabilityRoleMappings`). Seven contextual PRINCE2 role slots (`executive`, `senior_user`, `senior_supplier`, `project_manager`, `team_manager`, `project_assurance`, `change_authority`) declare eligibility (`governance_framework=prince2`, `archived=false`), occupancy, incompatibilities and decision rights; `ScopeCrepeContextProvider` supplies accessible project ids, project roles, target project attributes, PRINCE2 roles/board roles/stage/tailoring/tolerance status and team relations.

`CapabilityAssignmentContributorInterface` was added to the framework capability resolver so app-domain project ACL rows can be projected as coarse capability assignments (`ProjectAccessService::capabilityAssignmentsForUser`), letting AppModel routes reach the service while `ProjectAccessService` keeps project/ACL row scope enforcement. `ProjectAccessService` now derives role decisions and access maps directly from `ProjectPolicies` role-operation matrices (`ProjectPolicies::projectPolicy()` and legacy policy descriptors are deleted), filters maps by token abilities and exposes `projectRolesForContext` for context projection. `Prince2Service` validates role-slot assignments (excluding self assignment), exposes `contextView` for the context provider and evaluates board decision rights through slot decision rights.

The legacy `ProjectModule`, `ProjectController`, `Prince2Controller`, route-policy descriptors, config roles/permissions, frontend `modules/projects.js`, `pages/project*.js`/roadmap/portfolio-report/sprint-review/work-item-detail page shells, project sidebar helpers and project `dataSource` methods were deleted with no compatibility adapter. Rich screens moved to `public/assets/js/ui/projects/` and mount inside framework-projected slots through `ui/projects/slots.js`, `ui/projects/shell.js` and `ui/projects/data.js` (projected method-client adapter with projected call mappings); generic framework screens cover the work-item list. PHP/DOM tests cover model/route/screen/slot declarations, HTTP runtime and effective-access parity, ACL-only contributor access, PRINCE2 slot validation/context/decision rights, project-scoped visibility, read-only/isolation/transfer/delete and projected slot rendering.

### 3.14 Implemented Doc Drawer AppModel port (#146)

Doc Drawer is now declared by `DocDrawerAppModel` and bound by `DocDrawerAppProvider` to the existing `DrawerService`, `DrawerConnectorService` and `DrawerArchiveService` boundaries. The model declares 8 objects (`drawer` root, `node` under drawer, `revision`/`comment`/`manifest`/`file` under node, `template`, `connector`), 53 method routes matching every Doc Drawer API route (drawers/nodes/revisions/comments/files/manifests/templates/connectors/archive/restore/ACL methods including multipart uploads and binary/JSON downloads), 6 screens/custom slots (library, drawer space, page, editor, history, file), queries/fields/actions, typed drawer/workspace/node/editor attributes and team/ownership relations with `treeRootResolver` metadata. The app-owned `app:doc_drawer:role_pack.core` role pack replaces config roles with `drawer_reader`, `drawer_author`, `drawer_reviewer`, `drawer_publisher`, `drawer_admin` and derived non-assignable `tenant_admin`, mapped to coarse AppModel capabilities (`drawer.view/edit/review/publish/manage/comment/workflow/manifest`) with tenant/team/drawer scopes and a default reader view mapping. `DrawerContextProvider` supplies active drawer/workspace/node/editor context, accessible drawer ids, drawer roles and drawer owner/member team relations.

`DocDrawerAppProvider` implements `AppModelContributorInterface`, `AppMetaContributorInterface` and `CapabilityAssignmentContributorInterface`: it binds all AppModel methods, moves scoped drawer metadata from the deleted module, contributes the context provider and projects drawer ACL rows via `DrawerAccessService::capabilityAssignmentsForUser` as coarse capability assignments so AppModel routes reach services while `DrawerAccessService` keeps drawer/node/team/ACL row scope, node restrict-only inheritance, effective previews, approval/four-eyes verdicts and signing constraints. `DrawerPolicies` now supplies direct role-operation matrices/object helpers (no `drawerPolicy()` descriptors); `DrawerService` uses `DrawerAccessService::rolePermissionMap()` for previews and role-aware operations.

The legacy `DrawerModule`, `DrawerController`, `DrawerConnectorController`, route-policy descriptors, config roles/permissions, frontend `modules/doc-drawer.js`, `pages/drawer*.js` page shells, plugin-sidebar branch and Doc Drawer `dataSource` convenience methods were deleted with no compatibility adapter. Rich screens moved to `public/assets/js/ui/drawer/` and mount inside framework-projected slots through `ui/drawer/slots.js`, `ui/drawer/shell.js` and `ui/drawer/data.js` (projected method-client adapter with FormData uploads and download responses); the drawer tree sidebar moved to `ui/drawer/sidebar.js`. PHP/DOM tests cover model/route/screen/slot declarations, HTTP runtime and effective-access parity, ACL-only contributor access, drawer/node/editor context attributes, manifest signing/verification, upload/download, connectors, archive/restore, read-only/isolation/transfer/delete and projected slot rendering.

### 3.15 Implemented Governance AppModel port (#147)

Governance is now declared by `GovernanceAppModel` and bound by `GovernanceAppProvider` to the existing `DataLifecycleService`, `GovernanceComplianceService`, `GovernanceLedgerService` and `PrivacyRequestService` boundaries. The model declares 15 objects (`lifecycle`, `lifecycle_policy`, `lifecycle_approval`, `lifecycle_hold`, `compliance`, `compliance_framework`, `compliance_template`, `assessment`, `obligation`, `finding`, `schedule`, `service_dossier`, `evidence`, `audit_ledger`, `privacy_request`), 64 authenticated method routes, 6 explicit public privacy routes under `/api/privacy/*`, 6 screens/custom slots (lifecycle, compliance, service dossiers, dossier detail, audit & evidence, privacy), queries/fields/actions, typed attributes/relations and the app-owned `app:governance:role_pack.core` role pack replacing config roles (`manager`, `risk_manager`, `reviewer`, `board`, `auditor`, `privacy_officer`, plus derived non-assignable `tenant_admin` and `scoped_responder` with `capabilityRoleMappings`/default responder mapping). Eight contextual role slots (`service_owner`, `evidence_owner`, `assessor`, `reviewer`, `board`, `risk`, `auditor`, `privacy`) declare eligibility, occupancy, incompatibilities and decision rights; `GovernanceContextProvider` supplies governance roles/staff flags, target attributes (assessment/finding/obligation/dossier/audit/privacy), workspace context and team relations.

`GovernanceAppProvider` implements `AppModelContributorInterface`, `AppMetaContributorInterface` and `DataAdminContributorInterface`: it binds every method and explicit public route, contributes Governance metadata/access maps and controlled vocabularies to Data administration, and registers the context provider. `GovernancePolicies` now provides direct `can()`/`accessMap()` capability/scope/ownership/constraint decisions over internal operation definitions used by all Governance services (no legacy route-policy descriptors). `PrivacyController` remains only as the thin public privacy facade.

The legacy `GovernanceModule`, `GovernanceController`, `GovernancePrivacyController`, route-policy descriptors, config roles/permissions, frontend `modules/governance.js`, `pages/governance*.js`/`pages/privacy.js` page shells, `plugin-sidebar` Governance branch and Governance/privacy-staff `dataSource` convenience methods were deleted with no compatibility adapter. Rich screens moved to `public/assets/js/ui/governance/` and mount inside framework-projected slots through `ui/governance/slots.js`, `ui/governance/shell.js`, `ui/governance/data.js`, `ui/governance/sidebar.js` and `ui/governance/page-error.js`; the public `#/privacy` page loads from `ui/governance/privacy.js` with public trust-centre `dataSource` methods kept. PHP/DOM tests cover model/route/screen/slot declarations, HTTP runtime and effective-access parity, rollback of legacy policy descriptors/config roles, role-pack/scoped-responder boundaries, lifecycle/compliance/evidence/finding/obligation/schedule/dossier/PDF/audit/export/privacy flows, context/role slots, read-only/isolation/transfer/delete, projected slot mounting, multipart evidence upload/download adapter mappings and sidebar relocation.

### 3.16 Implemented Tiny Tickets service-desk and request-workflow AppModel port (#148)

`TinyTicketsServiceDeskAppModel` declares the first Tiny Tickets port slice (#148) and `TinyTicketsAppProvider` binds it through `TinyTicketsServiceDeskDispatcher` to the existing service boundaries; the #149 ITSM/CMDB/customer/reporting slice is layered on the same model in §3.17. The model declares 17 objects (`ticket`, `major_incident`, `task`, `approval`, `service_request`, `service_catalog_item`, `support_queue`, `routing_rule`, `sla_level`, `sla_calendar`, `sla_policy`, `sla_alert`, `service_profile`, `operations_dashboard`, `knowledge_article`, `saved_view`, `attachment`), 74 authenticated method routes, 2 explicit public tokenised knowledge-feedback routes, 13 screens/custom slots, typed service-desk attributes/relations and the app-owned `app:tiny_tickets:role_pack.service_desk` role pack (the 20 Tiny Tickets service-desk/ITSM roles plus derived non-assignable `tenant_admin` and `workflow_partner`, with capabilityRoleMappings for core administrators plus Governance/Skywriter workflow partners). `TinyTicketsContextProvider` supplies requester/staff/agent/manager/data-manager flags, service-desk roles, ticket/SLA/queue/workflow attributes and team relations.

`TinyTicketsAppProvider` implements `AppModelContributorInterface`, `AppMetaContributorInterface`, `DataAdminContributorInterface` and `AuthorizationPolicyContributorInterface`: it binds all service-desk methods/public routes, contributes major-incident/workflow/knowledge metadata, service-catalogue/support-queue/routing-rule DataAdmin resources and the `incident`/`major_incident`/`service_request`/`task`/`approval`/`knowledge_article`/`saved_view` policy descriptors used by services. Config Tiny Tickets roles/permissions moved into the app role pack (offline/framework migration-compatible legacy role mappings remain for non-service-desk apps), and `App.php` now accepts authorization policy contributions from runtime providers as well as legacy modules.

The legacy `IncidentModule`, `WorkflowModule`, `ServiceRequestModule`, `ServiceCatalogModule`, `SupportQueueModule`, `RoutingRuleModule`, `KnowledgeModule`, `ViewModule` and `AttachmentModule`, their controllers, manual routes, frontend module descriptors/pages and ported `dataSource` convenience methods were deleted; the remaining portal/notification/category routes and all core/admin/platform/integration modules were ported in #150, while the app-owned role packs drive capability evaluation. Rich screens moved to `public/assets/js/ui/tiny-tickets/` and mount through framework-projected slots (`ui/tiny-tickets/slots.js`, `shell.js`, `data.js`); shared widgets (`workflow-panel`, `knowledge-panel`, `attachments`) use the projected adapter or direct AppModel route fallback, and unported pages use the adapter for moved lookups. PHP/DOM tests cover model/route/screen/slot counts, app role pack/scopes/context, incidents/major command/task/approval/catalogue/request/routing/queue/SLA/service-profile/operations/knowledge/views/attachment HTTP parity, metadata/DataAdmin contributions, effective access, read-only/isolation/transfer/delete and projected slots/multipart downloads.

### 3.17 Implemented Tiny Tickets ITSM/CMDB/customers/reporting AppModel port (#149)

`TinyTicketsItsmAppModel` extends the service-desk AppModel declaration with the remaining ITSM slice and `TinyTicketsItsmDispatcher` binds its methods and public routes to existing services. The extension declares 16 objects (`asset`, `change`, `change_template`, `change_calendar_window`, `release`, `problem`, `feedback`, `pir`, `improvement_action`, `vulnerability`, `customer_organisation`, `customer_contact`, `customer_site`, `contract`, `report`, `report_subscription`), 72 authenticated method routes, 2 explicit public post-closure feedback routes (`GET/POST /api/feedback/{token}`) and 17 screens/custom slots; combined with #148 and the #150 Tiny Tickets portal/category/notification additions the Tiny Tickets AppModel is 35 objects, 152 authenticated methods, 22 explicit public/provider routes and 30 screens. `TinyTicketsContextProvider` adds typed actor flags (change manager/coordinator, problem manager, configuration manager, security manager) and active asset/change/problem/release/customer/contract attributes; the existing app role pack covers all ITSM roles.

`TinyTicketsAppProvider` now contributes asset/DCIM, release, customer/contract, SLA/report metadata pickers and `customers`, `sla_levels`, `sla_calendars` and `sla_policy` DataAdmin resources, registers the asset/change/problem/improvement/customer/report policy descriptors from `AssetPolicies`/`ChangePolicies`/`ProblemPolicies`/`ImprovementPolicies`/`CustomerPolicies`/`ReportPolicies`, and deletes the legacy `AssetModule`, `ChangeModule`, `ProblemModule`, `ReleaseModule`, `ImprovementModule`, `CustomerModule`, `SecurityModule` and `SlaModule` sources. Legacy controllers (`AssetController`, `ChangeController`, `ChangeTemplateController`, `ChangeCalendarWindowController`, `ProblemController`, `ReleaseController`, `ImprovementActionController`, `PirController`, `FeedbackController`, `CustomerController`, `VulnerabilityController`, `ReportingController`, `ReportSubscriptionController`), their modules and frontend descriptors (`assets`, `changes`, `problems`, `releases`, `improvement`, `customers`, `slm`) and pages moved from `pages/` to `ui/tiny-tickets/` were deleted, along with ported `dataSource` convenience methods; public tokenised feedback methods remain on the plain boundary. Projected slots/data/shell adapters cover the moved pages, including CSV KPI export URLs and report/subscription query filters, and all method/query contracts are generated from the AppModel; OpenAPI remains 680 paths / 933 routes / 54 policy object types. PHP/DOM tests cover #149 model/route/screen/slot counts, app role-pack/context, assets/DCIM, changes/templates/calendar, releases, problems, feedback/PIR/improvement, vulnerabilities, customers/contacts/sites/contracts, reports/KPI CSV/subscriptions, public feedback routes, metadata/DataAdmin/policy contributions, projected navigation and adapter mappings.

### 3.18 Implemented Core identity/team/admin/platform/integration AppModel port (#150)

`CoreAppModel` declares 27 core objects, 151 authenticated method routes, 16 screens/custom slots and 35 explicit routes (24 public/auth/setup/identity/standalone/health routes plus 11 delegated provider operation/handshake aliases) for users, teams/groups, access grants, tenants/control-plane provisioning, quotas, auth config/directory, sessions/MFA/context/effective-access, platform apps/grants/credentials/provider endpoints, translation catalogs, forms, data-admin catalogs/option lists/maker-checker changes, mail accounts/agents, outbox/notification bindings, personal notifications, webhook subscriptions/deliveries/events, SCIM users/groups, federation peers/external references and public/auth/provider boundaries. `CoreDispatcher` binds every method to the existing shared services/controllers, while `CoreContextProvider` supplies platform/master/tenant-admin, token/grant/on-behalf-of/delegated-app/actorless, read-only/environment/workspace and team attributes/relations. The app-owned `app:core:role_pack.core` role pack maps core master/platform/tenant/delegated, data, message-gateway, integration-client and SCIM roles plus a default member mapping, with capability aliases for legacy core permissions so restricted token abilities keep working.

`CoreAppRuntimeProvider` contributes the Core AppModel, policy descriptors (`CorePolicies::policy()`), DataAdmin groups/lists resources and platform/data-admin/webhook/category metadata; `TinyTicketsAppProvider` absorbs category/notification-settings metadata, category DataAdmin resources, notification binding capability/role mapping and explicit delegated portal provider routes, and no longer returns legacy modules. All 15 legacy core/admin/platform/integration modules (`AdminModule`, `CategoryModule`, `ControlModule`, `CoreModule`, `DataAdminModule`, `FederationModule`, `I18nModule`, `IdentityFederationModule`, `IntegrationModule`, `NotificationSettingsModule`, `PlatformModule`, `ScimModule`, `StandaloneModule`, `TinyTicketsPortalModule`, `UserNotificationModule`) and their frontend module descriptors (`admin`, `categories`, `integrations`, `notification-settings`, `platform`, `privacy`) were deleted; ported `dataSource` methods were removed while public setup/session/login/password reset/invite/OIDC/privacy feedback/trust-centre methods and the generic `callAppMethod`/`getForm`/`getEffectiveAccess` boundary remain. Core administration pages moved to `public/assets/js/ui/core/` and mount through `ui/core/slots.js`, `shell.js` and `data.js` projected method adapter (FormData mail import, download export and direct route fallback).

OpenAPI stays at 680 paths / 933 routes / 54 policy object types with all route coverage generated from AppModels; PHP/DOM tests cover Core model/screen/route/role-pack/context counts, deleted modules/descriptors/dataSource methods, users/teams/tenants/platform/data-admin maker-checker/categories/lists/mail/agents/notification inbox/outbox/webhooks/i18n/federation/SCIM HTTP parity, effective-access screen projection, delegated app-token provider/portal routes and projected core adapter/slot mounting.

### 3.19 Implemented Closure (#151)

#151 removed the remaining legacy module/frontend/UI paths with no compatibility adapter or dual metadata source. Deleted/drained: `src/Modules/*` (`ModuleRegistry`, `ModuleInterface`, `AppModuleContractTrait`, `NullMetaTrait`), `src/Contracts/AppModuleInterface.php`, `App::$modules` and provider `modules()` declarations, `PluginCatalog::moduleIds()/appForModule()`, manifest `moduleId`/`moduleIds`/`frontendModules` keys, `bin/openapi.php` module-directory scanning, frontend `public/assets/js/modules/index.js`, `public/assets/js/config/navigation.js`, `public/assets/js/ui/plugin-sidebar.js`, legacy `routeDecision`/`canAccessRoute`/`canSeeNavItem` helpers and the unused `app.js` route guard; `appEnabled` lives in `public/assets/js/core/authorization.js`. The framework runtime owns all authenticated routes/navigation/screens; `ui/shell.js` is limited to the public layout and lightweight direct-component fallback shell, and per-app `ui/*/slots.js` components use projected data/shell adapters.

Runtime/infrastructure fixes completed with closure: `EffectiveAccessService` no longer persists per-method `evaluation_context` audit snapshots (the 30s timeout caused `/api/auth/effective-access` to fail and the browser to render NotFound for every page); browser boot now uses the lightweight `view=shell` route index, lazy-loads and reuses one app's compact projection (`?app=<id>`, method field contracts as name/flag arrays over object fields), registry snapshot hashes are memoized/invalidated on registration, and duplicate per-route projection fetches are removed; asset cache-busting versions scan nested JS/CSS assets and `.htaccess` sends `no-cache, must-revalidate` for JS/CSS. Final verification passed PHP (298 tests), DOM (290 tests), i18n, OpenAPI (`680 paths / 933 routes / 54 policy object types`), Python Skywriter MVP/backend unit tests, `php bin/skywriter-compose-check --static-only` and `git diff --check`; a live installed server verified root, tenant root, session and authenticated `/api/auth/effective-access` responses (200) without timeout. Closure tests assert the deleted legacy paths/contracts/metadata keys are absent and that the effective-access projection does not write per-method audit rows. README, design/architecture/authorization/testing/demo docs, per-app docs, the product model and OpenAPI notes reflect the final framework model.

### Sequencing with UI design and Skywriter backend

- **UI overhaul design** is a separate design-only milestone **18** (`docs/ui-overhaul.md`, #153–#159), consuming this framework design and defining persona homes, Skywriter cloud-management screens, role dashboards/saved views, ownership/cost, approvals/bulk, form/maturity standards and the backend/UI slice map. It adds no UI implementation.
- **UI implementation is bundled with backend slices**: milestone 16 (#120–#132) is retitled backend **+ paired UI**; each backend issue implements/tests its paired UI from milestone 18's design once the handler/API exists, so there are no production-looking UIs against missing endpoints. Backend contract work can proceed in parallel with design milestone 18.
- **Port order decision:** Sale Sail (#141) and Work Plaza (#142) remain first as small framework proofs; Skywriter remains the largest/highest-risk app, so framework tests include a Skywriter-shaped complex fixture (#133: platform+tenant tree, team ownership/sharing, role slots, context/attributes/workflow/time, query pushdown/cache, custom slots) before ports, and any gap is fixed before Skywriter #143/#144. Skywriter UI consumes milestone 18 specs and bundles backend-dependent screens with milestone 16 issues.
- **Skywriter host lifecycle/config management** is planned as milestone **19** (#160–#162): external config-management executor selection (Ansible/AWX/SSH leading candidate), SSH trust bootstrap for KVM hosts/VMs, and controlled KVM host OS/package updates with maintenance/drain/rollout/rollback/drift; hosts first, guest day-2 config after; no new core dependencies.

### Framework core/runtime steps

| Step | Issue | Outcome |
| --- | --- | --- |
| 1 | **#133** Kernel AppModel contracts, registries and startup validation | Schema-versioned AppModel/object/method/tree/query/screen/capability/role/context contracts, registry and validation matrix + fixture. |
| 2 | **#134** Scoped capability RBAC, core capability catalogue and app-owned role packs | Capability registry, core capability families, app-owned role packs/definitions, scoped assignments, actor kinds and tests. |
| 3 | **#135** Team hierarchy, manager/member/consumer relations and resource ownership | Shared teams extended with kind/hierarchy/managers/deputies/members; universal owner/shared/consumer metadata + scoped query predicates. |
| 4 | **#136** EvaluationContext, context providers and role-slot extension contract | First-class context resolution, standard/app context providers, contextual role slots/role resolvers and context audit. |
| 5 | **#137** Generic method dispatcher, query/field enforcement and generated route/policy/OpenAPI | One dispatcher/query/field/input/audit runtime, generated routes/OpenAPI/policy coverage and query validation. |
| 6 | **#138** Context-aware effective-access/query projection; remove provisional gatekeeping | Versioned projection endpoint/contract from same resolver, parity tests, delete `UiGatekeeping*`/`access.ui`/`core/gatekeeping.js`/Skywriter descriptor. |
| 7 | **#152** Versioned resolved-access and query cache with dependency invalidation | Cache interface/layers, dependency versions/reverse-index invalidation, validity expiry, HA-shared invalidation contract, query scope-set caching and correctness/perf tests. |
| 8 | **#139** Framework-owned UI runtime | Generic shell/object-tree navigation/context routes, compiled list/detail/form/action screens, custom slots and DOM fixture tests. |
| 9 | **#140** Offline migration tooling for framework persisted formats | Dry-run/idempotent migration scripts for role/assignment/team/ownership shapes; no runtime compatibility readers. |

### App port steps (one by one, after framework steps)

| Step | Issue | Scope |
| --- | --- | --- |
| 10 | **#141** Sale Sail (implemented, §3.9) | First proof: app-owned roles, team/owner/consuming semantics, generic CRUD/screens/custom slots; legacy module/route/policy/sidebar/page metadata removed. |
| 11 | **#142** Work Plaza (implemented, §3.10) | Catalogue/requests/products/approval/feedback/portal objects, role pack/context, delegated portal boundaries, generic desk list and custom portal slots; legacy module/controller/page/sidebar metadata removed. |
| 12 | **#143** Skywriter fleet/compute/resources (implemented, §3.11) | Sites/site cells/hosts/clusters/storage/network/volumes/quotas/IPs/ACLs/VM specs/pools/templates/ISOs/VMs/console/guest images/CMDB AppModel objects/methods/screens/custom slots; app-owned role pack, platform/tenant + ownership context and offline ownership migration; legacy fleet/resource module routes/page/sidebar/dataSource paths removed. |
| 13 | **#144** Skywriter operations/plans/approvals/billing/recovery/observability/settings (implemented, §3.12) | Complete Skywriter port: operations/plans/leases/approvals/usage/billing/backups/DR/rollouts/healing/alerts/audit/secrets/enrollment/settings; app-owned role pack/context, direct service policy maps, framework screens/custom slots and provider callback routes; legacy module/policy/page/sidebar/dataSource metadata removed. |
| 14 | **#145** Scope Crepe (implemented, §3.13) | Project tree/work items/sprints/standups/ceremonies/PRINCE2 with app-owned PRINCE2 role slots/context and custom board/chart slots; app-owned role pack/ACL capability contributor, direct ProjectPolicies matrices and projected rich slots replace legacy module/controllers/policy/page/sidebar/dataSource paths. |
| 15 | **#146** Doc Drawer (implemented, §3.14) | Drawer tree/editor/history/ACL/manifests/connectors/archive with custom editor/preview slots and team ownership; app-owned role pack/context/ACL contributor, direct DrawerPolicies matrices and projected rich slots replace legacy module/controllers/policy/page/sidebar/dataSource paths. |
| 16 | **#147** Governance (implemented, §3.15) | Lifecycle/compliance/privacy/audit/evidence/dossiers with app-owned Governance roles/slots/context and custom report/PDF slots; direct GovernancePolicies, projected ui/governance slots and explicit public privacy routes replace legacy module/controller/policy/page/sidebar/dataSource paths. |
| 17 | **#148** Tiny Tickets service desk/workflow (implemented, §3.16) | Incidents/timeline/attachments/tasks/approvals/queues/routing/catalogue/service requests/SLA/dashboard/knowledge/views + app role pack/context; projected ui/tiny-tickets slots replace legacy modules/controllers/pages/dataSource paths. |
| 18 | **#149** Tiny Tickets ITSM/CMDB/customers/reporting (implemented, §3.17) | Changes/templates/calendar/releases/problems/feedback/PIR/improvement/CMDB+DCIM/vulnerabilities/customers/contacts/sites/contracts/service-owner+KPI reports/report subscriptions + role context; projected tiny-tickets slots replace legacy modules/controllers/pages/dataSource paths. |
| 19 | **#150** Core identity/team/admin/platform/integration objects (implemented, §3.18) | Users/teams/roles/assignments, tenants/platform apps/grants/credentials/federation, auth/security/SCIM/OIDC, i18n/forms/data admin, mail/outbox/notifications/webhooks/jobs, explicit public/auth/provider operations. |
| 20 | **#151** Closure (implemented, §3.19) | Delete remaining legacy module/frontend/UI paths, assert no old route/sidebar/page/UI-gatekeeping references, full PHP/DOM/i18n/OpenAPI/Skywriter/Python/compose verification, docs/demo/product-model closure. |

## 12. Final acceptance criteria

- A fixture app declares objects/methods/trees/screens/role pack/context providers and gets working endpoints, policy enforcement, scoped/context queries, navigation, list/detail/form screens and OpenAPI from one model with no core edits.
- Manager/owner/team-member/consuming-team and app role-slot/model semantics work consistently on list/count/detail/mutation/query and effective access; tenant administration/platform boundaries remain separate.
- Effective access is context-aware and agrees with endpoint enforcement in tests; browser requires no role/permission checks; bots/delegated/actorless principals cannot exceed role/scope/token/grant ceilings.
- Ported apps have no hand-written route list, custom sidebar branch, page shell metadata or duplicate authorization descriptor; all role models are app-owned capability mappings/extensions.
- Kernel contains no app-specific/role-specific conditionals; startup/tests fail on model/capability/context/licence drift.
- No new core dependencies; external agents/workers remain outside core; all persisted changes have offline migration scripts.
