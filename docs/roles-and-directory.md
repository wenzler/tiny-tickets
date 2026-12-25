# Roles, scopes and per-tenant directories

Tiny Tickets uses BMC Helix-inspired role names and **scoped role assignments** rather than a single flat role per user. The full layered model (tenant isolation, actor context, capabilities, scoped assignments, object policy, field redaction, cross-app boundaries and the enterprise layering gaps) is documented in [`authorization-layering.md`](authorization-layering.md); the contributor direction is in [`design-vision.md`](design-vision.md). Tenant-aware login resolves the tenant before authentication (`/t/<slug>/`, host/domain/subdomain, `tenant` query/body or shared selector); duplicate email addresses are allowed across tenants and resolved inside the selected tenant, while platform principals (`core:platform_administrator`, compatibility `core:master_administrator`) remain in the control plane above tenants.

## Role catalog

Roles are capability bundles defined in `config/itsm/*.json`. Users can hold several assignments at once; permissions across all assignments are additive (no implicit deny rules).

| Role | Typical scope | Summary |
| --- | --- | --- |
| `platform_administrator` | Platform | Platform control-plane principal: provisions tenants, domains/DNS policy, storage providers/regions, app catalogue and platform health/settings. No tenant business data access unless also granted `tenant_administrator` assignments for specific tenants or an explicit `all_tenants` grant. Control-plane identity (`tenantId: null`). |
| `master_administrator` | Global (temporary compatibility) | Temporary composition of `platform_administrator` plus an all-tenants `tenant_administrator` grant. Kept for compatibility; the clean model is platform scope plus explicit tenant-administrator assignments. |
| `tenant_administrator` | Tenant (one or many) | Regular tenant-scoped administration role assigned over one or more tenants (`scope tenant:<id>` or explicit `all_tenants` grant). Manages users/roles/password (local accounts or directory provisioning), support groups, CIs, routing, mail queues, tenant storage profile/app bindings, branding/domains, app enablement, backup/restore, tenant settings and directory/authentication configuration (`admin.auth`). Cannot create tenants or grant platform/master administrator. |
| `delegated_administrator` (`core:delegated_admin`) | Tenant / bounded `admin_area` scopes | Tenant administrator delegate with one or more `admin_area` assignments (`users`, `groups`, `mail`, `audit`). Manages only the granted administration area: ordinary users/roles/tokens, teams/groups, mail accounts/notification bindings or auth/attachment audit logs. Cannot edit tenant/delegated administrators, grant delegated/privileged roles, change tenant settings or use other administration areas. See [Delegated administration](#delegated-administration). |
| `incident_manager` | Tenant / queue / CI | Sees every incident in their assignment scope, manages CIs/assets, routing, groups and email outbox visibility. |
| `incident_coordinator` | Tenant / queue / CI | Works incidents within scope (update, assign, internal notes, internal link), relates CIs to incidents. |
| `change_manager` | Tenant / queue / CI | Approves/rejects changes in scope (four-eyes; sole eligible change manager self-approval is audited, strict four-eyes blocks it), manages change process and full change visibility. |
| `change_coordinator` | Tenant / queue / CI | Creates/coordinates changes in scope, submits for approval, records implementation; full change visibility without approval rights. |
| `asset_manager` | Tenant / queue / CI | Registers, updates, decommissions and reactivates CIs in scope. |
| `security_manager` | Tenant | Vulnerability management: imports vulnerability data via the API and reviews matched CI findings; has `vulnerabilities.view`/`vulnerabilities.manage` and `assets.view` but not `assets.manage`. |
| `message_gateway` | Tenant | Application role for `bin/mail-agent` API tokens (`mail.agent`). |
| `ci_discovery` | Tenant | Application role for CI discovery/autoregistration tokens (`ci.register` and `ci.updateAny`, further restricted by token type). |
| `service_requester` | Tenant | Self-service portal user: reports incidents, follows up on their own tickets; CI ownership still grants My CIs / basic change views. |

Role identifiers are exact canonical namespaced ids from `config/itsm/roles.json` (`core:*` / `app:<appId>:*`); `Roles::canonical()` only trims whitespace and retains no aliases. Previously documented pre-namespacing role keys (`master_admin`, `tenant_admin`, `manager`, `agent`, `change_agent`, `requester`) are retired and rejected on input; retired roles with persisted assignments move through explicit offline `bin/migrate-*` scripts (for example `bin/migrate-governance-privacy-roles`). The `role`/`roles` user-input shorthand remains supported as a way to create tenant-scoped assignments, not as role-name aliasing.

## Scoped assignments

A role assignment is `{role, scopeType, scopeId}` with `scopeType`:

- `platform` - platform control-plane scope (`scopeId` null; only `core:platform_administrator`)
- `all_tenants` - explicit tenant-administrator grant across all tenants (`scopeId` null; only `core:tenant_administrator`)
- `tenant` - whole active tenant (`scopeId` null) or one specific tenant in a tenant list (`scopeId` = tenant id, `core:tenant_administrator`)
- `queue` - a support group / support queue (`scopeId` = group id)
- `ci` - a specific configuration item (`scopeId` = asset id)
- `project` / `drawer` - a Scope Crepe project or Doc Drawer drawer (`scopeId` = object id)
- `team` - an existing active shared kernel Teams & groups record (`groups.json` / `/api/groups`, `scopeId` = group id). Team membership is `UserDTO.groupIds`; team managers/authority use role assignments at `team:<groupId>` (for example a manager role scoped to a team). Support-queue routing remains Tiny Tickets application configuration, not a separate team store. Team-scoped assignments narrow authority to that team and never become tenant-wide admin; inactive/cross-tenant team scopes are rejected for new assignments.
- `admin_area` - one bounded tenant administration area (`scopeId` = `users`, `groups`, `mail` or `audit`; only for `core:delegated_admin`; area definitions live in `config/itsm/delegated-admins.json`)

Examples:

- `incident_coordinator` at `queue:Network Team` - can view/update/comment on incidents routed to Network Team only; cannot see another queue's incidents.
- `asset_manager` at `ci:CI-000001` - can update/decommission that CI only; other CIs are 404/hidden.
- `change_manager` at `ci:CI-000001` - approves changes affecting that CI in scope; self-approval follows the tenant approval policy (blocked while another eligible approver exists or strict four-eyes is enabled).
- `service_requester` at `tenant` plus `incident_manager` at `queue:Service Desk` - combines self-service creation with queue management.
- `core:delegated_admin` at `admin_area:users` plus `admin_area:audit` - manages ordinary tenant users and reads auth/attachment audit logs, but cannot manage groups, mail accounts, tenant settings or administrative targets.

`AuthContextDTO` exposes capability checks (`can`), scoped checks (`tenantCan`, `allowsScoped`, `scopedQueueIds`, `scopedCiIds`, `scopedTeamIds`) and team helpers (`teamIds`, `isTeamMember`, `managesTeam`); services apply scope predicates to lists and object actions. Tenant-wide roles behave as before. Shared kernel Teams & groups (`GroupDTO`/`GroupService`, `users.json` `groupIds`, `/api/groups`, `config/forms/team.json`) own tenant team identity/membership and are valid ACL principals; `AuthorizationService` and `ScopedResourceDefinition`/`ScopedResourceService` accept `team` scope with `teamId`/`teamIds` object fields, and team-scoped user assignments remap through the shared group map on tenant export/clone. Doc Drawer uses team ownership (`DrawerDTO.teamId`) so team members read and team-scoped drawer admins manage/approve only that drawer/team, while tenant-scoped `drawer_admin` stays an explicit tenant-wide administrator. See [`authorization-layering.md`](authorization-layering.md) for the design and enterprise gaps.

## HTTP, CSP and session hardening

API responses and the HTML shell send `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy: camera=(), microphone=(), geolocation=()`, `Cross-Origin-Opener-Policy: same-origin`, `Cache-Control: no-store` and a same-origin CSP (`frame-ancestors 'none'`, `base-uri 'self'`, `form-action 'self'`, `object-src 'none'`). HSTS is opt-in via `TINY_TICKETS_HSTS`/`TINY_TICKETS_SECURITY_HSTS` and `TINY_TICKETS_HSTS_MAX_AGE`; enable it only after every route is HTTPS-terminated. Session cookies remain `HttpOnly` with configurable `SameSite` (`Lax` default, `Strict`, `None` forces `Secure`) and `Secure` auto-detected from HTTPS or explicitly set via environment variables. See [`authorization-hardening.md`](authorization-hardening.md).

## OIDC, MFA, password reset/invite and session controls

Tenant authentication security is configured through `GET/PUT /api/tenants/{id}/auth-config` (`core:admin.auth` or master; sanitized read for admin roles) and the Administration -> Authentication form (`config/forms/auth_security.json`). Optional OIDC authorization-code + PKCE single sign-on supports encrypted write-only client secrets, discovery or explicit endpoints, allowed email domains, group-claim role mappings and JIT provisioning (`authSource: oidc`, no local password); ID tokens are signature/issuer/audience/nonce/expiry validated and tests use an injected mock transport. Local/LDAP/Basic and master break-glass remain available; Basic auth is rejected for MFA-enabled accounts.

SCIM 2.0 provisioning uses the API-only `core:scim_provisioner` role/token type `scim` (`core:scim.provision`) and is documented in [`scim.md`](scim.md); tenant quotas/rate limits are documented in [`quotas.md`](quotas.md).

Password reset (`POST /api/auth/password/forgot`, `POST /api/auth/password/reset`) and admin invitations (`POST /api/users/{id}/invite`, `POST /api/auth/invite/accept`) queue single-use hashed tokens through the tenant mail outbox and expose public `#/forgot-password`/`#/reset-password` pages; reset/invite revokes existing sessions and never enumerates accounts. TOTP MFA with hashed recovery codes, login challenges, optional all-user/privileged enforcement, session listing/revocation and idle/absolute timeouts are managed from `#/account/security`; auth events are recorded in a bounded scrubbed audit trail (`GET /api/auth/events`). See [`auth-hardening.md`](auth-hardening.md).

## Field-level permissions

Sensitive field facets are defined in `config/itsm/fields.json` (`fieldAccess.facets`) and evaluated by `src/Services/FieldAccessService.php` using additive capability/token permissions with optional owner/requester self-read exceptions. Built-in facets cover requester contact details, internal notes, contract terms, commercial service-request fields and user audit/token metadata. Services project visible objects first and then redact denied fields, attaching an explicit `fieldAccess` `{facet: {read, write}}` map and `redactedFields` list. `GET /api/auth/context` exposes `meta.fieldPermissions` (facet definitions, field lists, permissions and evaluated read/write booleans); `FieldAccessService::assertCanWrite()` enforces write facets on contract create/update. See [`authorization-hardening.md`](authorization-hardening.md) for the facet table and response examples.

## Delegated administration

`core:delegated_admin` grants `core:delegated.users`, `core:delegated.groups`, `core:delegated.mail` and `core:delegated.audit` at role level, but access is bounded by `admin_area` role assignments configured from `config/itsm/delegated-admins.json`:

- `users` - manage ordinary tenant users, invites and user tokens (`/api/users`, `/admin/users`), with audit metadata redaction unless the `audit` area is also granted.
- `groups` - manage support groups/teams (`/api/groups`, `/data/groups`).
- `mail` - manage mail accounts/agents and notification bindings (`/api/mail-accounts`, `/api/mail-agents`, `/api/notifications/settings`, `/admin/mail`, `/admin/notification-settings`).
- `audit` - read scrubbed authentication and attachment audit logs (`/api/auth/events`, `/api/attachments/audit`, `/admin/auth`).

Area guards are layered on existing `CorePolicies` operations and `AuthContextDTO` scope checks, so tenant administrators keep their full capabilities and master break-glass is preserved. Delegated administrators cannot edit tenant/master/platform/delegated administrators, manage their tokens, grant `core:delegated_admin` or privileged roles, change their own roles, or use Administration routes outside their area; `PlatformService` shared admin metadata and the Administration sidebar only expose granted areas. Successful mutating delegated-admin HTTP requests are recorded as `delegated_admin_action` in `auth_events.json` with method, path and status. Metadata exposes `delegatedAdminAreas` for the scoped assignment form in `ui/form-renderer.js`, and the Users page labels `admin_area` scopes from metadata. See [`authorization-hardening.md`](authorization-hardening.md) for full details.

## Core authorization policy layer

The object/operation authorization layer lives in `src/Services/AuthorizationPolicyRegistry.php` and `src/Services/AuthorizationService.php` (decision result: `src/Dto/AuthorizationDecisionDTO.php`). It is dependency-free and in-process. Configured `config/itsm/roles.json` / `permissions.json` definitions seed the registry as the baseline capability layer; every domain module now contributes policy descriptors and services delegate object decisions to the shared resolver. `AuthContextDTO` capability and scoped helpers remain for coarse capability checks, scoped list queries and token composition.

### Policy contributors

Modules/apps implement `src/Contracts/AuthorizationPolicyContributorInterface.php` (`authorizationPolicy(): array`) and are registered by `App` without editing core services. A descriptor declares:

- `appId` and `objectTypes` (object type id => definition).
- `operations`: a list of operation names or an operation map with `permission`, `permissions`, `scopeTypes`, `appScopes`, `overrideRoles`/`allowMasterOverride` and optional `scopeFields`.
- `scopeTypes`: allowed assignment scopes (`tenant`, `queue`, `ci`, `project`, `drawer`, `global`).
- `roleGrants`: configured role id => operations (or `*` for all operations).
- `permissionGrants`: operation => configured permission references (validated against the permission catalog).
- `appScopes`: operation => delegated app-token scopes required when the caller is an app token.
- `ownership`: hook list (`operations`, `matches` callable, or declarative `fields` for owner-field matching).
- `acl`: hook list (`operations`, `grants` callable returning true for an explicit object grant).
- `constraints`: hook list (`operations`, `check` callable returning true/allow, false/deny, a stable deny reason code string, or null/abstain).
- `visibility`: callable (or list) used by `isVisible()` / `filterVisible()` collection helpers.
- `overrideRoles` (or `allowMasterOverride` / `allowAdminOverride`): explicit admin override roles; no implicit master bypass exists in policy decisions.

The registry normalizes lowercase object types/operations, rejects duplicate object types or operations, validates role/permission/scope references and validates hook callables before committing a descriptor.

### Decision precedence and reason codes

`AuthorizationService::decide($ctx, $objectType, $operation, $objectOrId, $context)` evaluates deny-by-default in this order: tenant mismatch, token abilities, delegated app scopes, explicit admin override, tenant-wide capability/role grants, scoped role assignments, object ACL hooks, ownership hooks and domain constraint hooks. Domain workflow/state rules belong in constraint hooks. `can()`, `accessMap()`, `decisionMap()`, `isVisible()` and `filterVisible()` use the same resolver.

Decision results carry stable reason codes: `allowed_tenant_capability`, `allowed_scoped_assignment`, `allowed_acl`, `allowed_ownership`, `allowed_domain_constraint`, `allowed_admin_override`, `denied_token_ability`, `denied_app_scope`, `denied_tenant_mismatch`, `denied_unknown_object_type`, `denied_unknown_operation`, `denied_domain_constraint` and `denied_default`. Results never include hidden ACL details.

### Security catalog

The versioned catalog (`schema: tiny-tickets-security-catalog-v1`, `schemaVersion: 1`) is derived from the same registry/resolver. It is returned as the `access` section of `GET /api/auth/context` and by authenticated `GET /api/auth/access`. It contains scope types, configured role permission grants, the permission catalog, object types with operations/operation policies/role grants/hook flags, stable reason codes and the actor's effective capability booleans. It never exposes object rows, ACL entries or secrets. The shared browser helper (`public/assets/js/core/authorization.js`) consumes this catalog and standard object `access`/`accessMap` decisions; legacy permission maps are ignored. Route authorization metadata and OpenAPI contract coverage are derived from the same policy registry through `RoutePolicyCatalog` and `php bin/openapi.php --check`.

## Core object access grants

Reusable additive object ACL rows live in `src/Dto/AccessGrantDTO.php`, `src/Contracts/AccessGrantRepositoryInterface.php`, `src/Data/Json/JsonAccessGrantRepository.php` and `src/Services/AccessGrantService.php`. Tenant data is stored in `access_grants.json` (version 1) on both JSON and SQLite (`access_grants` table, schema migration 6), with fields `id`, `tenantId`, `appId`, `objectType`, `objectId`, `principalType` (`user`, `group`, `directory_group`), `principalId`, `role`, `createdAt`, `updatedAt` and bounded `metadata`.

- **Gating and validation:** generic read/CRUD methods require `core:access_grants.manage` (granted to tenant administrators; master wildcard applies) unless an app registers a domain gate callback. `registerValidator($appId, $objectType, callable)` receives the normalized candidate, actor context and existing-object context so apps can restrict allowed roles, active users/groups, ceilings, metadata or caps (`200` grants per object by default). `replaceObjectGrants()` atomically replaces one object's entries and preserves IDs for unchanged principal+role tuples.
- **Generic API:** `GET/POST /api/access-grants` and `GET/PATCH/DELETE /api/access-grants/{id}` list/filter (`appId`, `objectType`, `objectId`) and mutate grants only inside the actor's active tenant; cross-tenant ids return 404/403 and mutations are refused in read-only mode.
- **Policy broker helpers:** `grantsForObject()`, `rolesForObject()`, `rolesForUser()` and `userHasRole()` look up grants for policy contributors. `aclHook($appId, $objectType, $allowedRoles)` builds an ACL callback directly usable in `AuthorizationPolicyContributorInterface` descriptors. Ownership-only apps can keep ownership in ownership hooks and do not need ACL rows.
- **Principal matching and previews:** `AccessPrincipalMatcher` centralizes direct user, support-group and synchronized directory-group matching (full DN or CN, case-insensitive). `effectiveGrantsForUser()` / `effectivePreview()` / `previewForObject()` support app hooks (`filter`, `merge`, `extra`) for inheritance, merge and ownership previews without copying role logic.
- **Tenant lifecycle:** grants are exported as `accessGrants`, cloned/imported with user, group and known object id remapping (directory-group strings preserved, missing mapped principals/objects skipped with warnings), and purged with the tenant tree/rows.
- **Offline migration:** `php bin/migrate-access-grants [--data-dir=DIR] [--sqlite=FILE] [--tenant=ID] [--dry-run]` normalizes tenant grant documents to the canonical v1 shape idempotently. App-specific ACL documents use the same offline dry-run pattern (`php bin/migrate-drawer-grants`, `php bin/migrate-project-grants`) and services keep no runtime legacy-format reader.

## Tiny Tickets incident, service request and workflow policies

`src/Services/IncidentPolicies.php` contributes descriptors for the `incident`, `major_incident`, `service_request`, `task` and `approval` object types through `IncidentModule`, `ServiceRequestModule` and `WorkflowModule`. Operations include incident `read`/`create`/`update`/`comment`/`comment_internal`/`assign`/`major_manage`, major-incident `manage`/`post_update`/`post_internal`, service-request `read`/`create`/`approve`/`reject`/`start`/`fulfill`/`cancel`/`reopen`, plus task/approval workflow operations.

- **Preserved precedence:** `read` uses tenant-wide `tickets.viewAll`/`service_requests.viewAll` for tenant capability, queue/CI scoped assignments for agents, and policy hooks for requester email/ownership, assignee/reported-by, support-group membership, synchronized queue scope, major-incident command roles and directory groups. `update` uses tenant-wide update capability, queue/CI scoped assignments, and assignee/reported-by ownership hooks. `comment_internal` and major-incident updates require both the capability and staff/command scope; domain workflow, SLA, four-eyes and state rules remain in the services.
- **Default deny and token semantics:** object-gated actions deny when no capability, scoped assignment, grant or ownership hook applies. Operation policies support `tenantPermissions`, `skipTokenCheck` and `capabilityOnly` to express token/scoped rules; explicit `allowMasterOverride` preserves master break-glass on these types.
- **Service integration:** `TicketService`, `ServiceRequestService`, `MajorIncidentService`, `TaskService` and `ApprovalService` delegate visibility, update, action, task/approval and parent-access decisions to `AuthorizationService`; controllers stay thin and `WorkflowParentService` delegates parent access to the owning services. Responses expose standard `access` maps and the browser consumes those maps directly (incident: `read`, `update`, `comment`, `comment_internal`, `assign`, `major_manage`; major panel: `read`, `manage`, `post_update`, `post_internal`; service request: `read`, `approve`, `reject`, `start`, `fulfill`, `cancel`, `reopen`; task/approval: `read`, `manage`, `complete`/`update`, `request`, `decide`, `cancel`).
- **Actors and audit:** API-only service accounts/bots use the same role, group and scoped decisions as human users; resolver bot updates/comments and dispatcher reassignment retain normal actor attribution, while invalid/inactive/non-capable assignees remain rejected by domain validation.

## Change, release and change calendar policies

`src/Services/ChangePolicies.php` contributes `change`, `change_template`, `change_calendar_window` and `release` descriptors through `ChangeModule`. `change` supports full visibility (`read_full`, tenant or scoped queue/CI `changes.viewAll`), owner-basic visibility (`read_basic`, approved/past changes limited to owned CIs), scoped manage/approve/reject operations using affected CI support groups and asset scopes, and explicit master break-glass. `change_template`/`change_calendar_window` use capability-only `read`/`manage`; `release` validates read/manage against the complete linked-change asset/queue scope (every linked CI and the release support group must be inside scope) using policy hooks instead of duplicated matrices.

`ChangeService`, `ReleaseService`, `ChangeTemplateService` and `ChangeCalendarWindowService` delegate access checks to `AuthorizationService`; change/release detail responses include standard `access` maps (`read`, `update`, `submit`, `approve`, `reject`, `start`, `complete`, `cancel`; release adds `mark_ready`, `record_outcome`, `link_pir`, `link_improvement`). Collision, freeze, approval/four-eyes, readiness, workflow and rollback rules remain domain logic, and change/release/calendar/template pages consume standard access maps directly.

## CMDB, customer, problem, knowledge, improvement, view and reporting policies

`AssetPolicies`, `CustomerPolicies`, `ProblemPolicies`, `KnowledgePolicies`, `ImprovementPolicies`, `ViewPolicies` and `ReportPolicies` contribute descriptors through their owning modules. `asset` supports tenant-wide `assets.view`/`assets.manage`/`ci.updateAny`, CI/queue scoped assignments, owner-based My CIs visibility, decommissioned read-only constraints, `reference` picker filtering and attachment operations. Customer organisation/contact/site/contract types separate normal `read`/`create`/`update` from the narrow Sale Sail `provider_read`/`provider_transfer` boundary while keeping cross-app grants and delegated scopes layered in `TinyTicketsCustomerApi`. Problem types preserve manage/close capability and terminal read-only state gates; knowledge types model published/author draft visibility and manage/publish/archive/reopen actions while keeping Work Plaza help limited to published `end_user` articles through the portal boundary. PIR, feedback and improvement descriptors preserve capability gates and standard action maps. Saved views enforce shared/private/owner/admin semantics and keep personal defaults out of tenant exports. Report descriptors cover service-owner and KPI access; KPI aggregation and CSV exports filter every dataset through object visibility, and service-owner profiles/reports share actor-filtered snapshots. Responses expose standard `access` maps on asset, customer, problem, knowledge, improvement/PIR/feedback, saved-view, service-profile and report payloads, while collision/freeze/approval/domain workflow rules remain in their domain services.

## Doc Drawer policy descriptors and ACL adapter

`src/Services/DrawerPolicies.php` contributes `drawer`, `drawer_node`, `drawer_folder`, `drawer_page`, `drawer_file`, `drawer_revision`, `drawer_comment`, `drawer_manifest`, `drawer_connector` and `drawer_archive_package` descriptors through `DrawerModule`. The drawer role operation grants (`app:doc_drawer:drawer_reader/author/reviewer/publisher/admin`) live in that policy descriptor and are exposed in the security catalog; `DrawerAccessService` derives its legacy short permissions from the registered policy, keeps the existing drawer/node ACL storage as a thin domain adapter and delegates every effective operation decision through `AuthorizationService` ACL hooks. Tenant-public/restricted drawer visibility, drawer-scoped User-page assignments, per-drawer user/group/directory-group ACL entries, node allowlists with restrict-only inheritance/break semantics, directory group DN/CN matching, effective previews, approval four-eyes and archive read-only state keep their existing behavior.

Drawer detail responses retain the historical `access` array for ACL entries for compatibility and add the standard decision map under `accessMap`; node detail/tree summaries, comments and manifest lists also expose `accessMap`. Drawer pages, modals and shared UI consume these maps through the shared authorization helper, and drawer role options come from module/catalog metadata rather than local role lists. Persisted drawer/node ACL documents use the canonical principal entry shape; `php bin/migrate-drawer-grants [--data-dir=DIR] [--sqlite=FILE] [--tenant=ID] [--dry-run]` normalizes existing entries offline, idempotently and without a runtime legacy reader.

## Scope Crepe policy descriptors and project ACL adapter

`src/Services/ProjectPolicies.php` contributes `project`, `work_item`, `sprint`, `standup`, `standup_session`, `ceremony`, `ceremony_record`, `prince2_governance`, `prince2_product`, `prince2_register`, `prince2_decision`, `project_access_preview`, `portfolio_roadmap` and `portfolio_report` descriptors through `ProjectModule`. The Scope Crepe project role operation grants (`app:scope_crepe:project_manager/product_owner/coordinator/member`) and role labels live in that policy descriptor and are exposed through the security catalog and manager-only project metadata; `ProjectAccessService` derives role permissions from the registered policy, keeps `project_access.json` as a thin domain ACL adapter and delegates effective decisions through `AuthorizationService` project/object ACL hooks. Tenant-wide roles, project-scoped Users-page assignments, ACL users/support groups/matched AD/LDAP directory groups, tenant admin/master break-glass, directory group DN/CN matching, previews, coverage warnings and inactive principal warnings keep their existing behavior.

Project overview/list/detail responses, project metadata options, portfolio roadmaps/reports, work items, sprints, standups/sessions, ceremony sessions/records, PRINCE2 workspaces/products/registers/decisions and project access previews expose standard `access` maps. Scope Crepe pages, the project access modal and portfolio views consume those maps through the shared browser authorization helper without legacy permission fallbacks; role options come from server payload or module/catalog metadata rather than local role lists. Project ACLs preserve project/user/group/directory-group remapping in transfer/clone/import and cascade deletion; `php bin/migrate-project-grants [--data-dir=DIR] [--sqlite=FILE] [--tenant=ID] [--dry-run]` normalizes stored project ACL documents offline and idempotently.

## Sale Sail CRM, offers and mail policies

`src/Services/SaleSailPolicies.php` contributes `sale_sail_lead`, `sale_sail_opportunity`, `sale_sail_offer`, `sale_sail_company`, `sale_sail_contact`, `sale_sail_activity`, `sale_sail_campaign`, `sale_sail_mail_thread`, `sale_sail_mail_message`, `sale_sail_mail_attachment`, `sale_sail_mail_settings`, `sale_sail_report`, `sale_sail_cold_calling_queue`, `sale_sail_onboarding_task`, `sale_sail_mail_agent` and `sale_sail_inbound` descriptors through `SaleSailModule` (plus unprefixed compatibility aliases for the CRM/mail domain types). Ownership visibility, unassigned inbound pool, claim/assign/transfer, manager offer approval/request-changes, strict two-person self-approval state, mail thread/message visibility/compose/send/retry, protected attachment access and capability gates are evaluated through core authorization decisions/constraints. `SaleSailService` and `SaleSailMailService` construct domain objects and delegate repeated visibility/manage helpers to `AuthorizationService`; standard `access` maps are attached to lead/opportunity/offer/company/contact/activity/campaign rows/details, overview, cold-calling queues, reports, mail threads/messages/attachments and mail settings. Sale Sail metadata option lists are filtered by the same visibility rules so hidden leads, opportunities, activities, companies and contacts do not leak. Sale Sail pages, offer/mail widgets and mail settings consume shared authorization metadata/access maps directly, while delegated provider grants and narrow Tiny Tickets customer/contract permissions remain layered through `TinyTicketsCustomerApi`.

## Work Plaza offerings, inventory, requests and portal policies

`src/Services/WorkPlazaPolicies.php` contributes `work_plaza_offering`, `work_plaza_product`, `work_plaza_request`, `work_plaza_incident`, `work_plaza_approval`, `work_plaza_feedback`, `work_plaza_help`, `work_plaza_overview`, `work_plaza_category` and `work_plaza_admin` descriptors through `WorkPlazaModule` (with unprefixed compatibility aliases). Offering ownership (`service_catalog.manageOwn` + owner match) and catalogue manager (`service_catalog.manage`) rules stay in policy constraints; product inventory visibility and product-manager corrections check `products.manage` and own/requester ownership; portal requests/messages/cancel/reopen and incidents/replies remain own-scoped; approval inbox decisions delegate to tiny-tickets approval capabilities; published end-user help visibility remains a domain constraint. `WorkPlazaService`, `WorkPlazaInventoryService` and `TinyTicketsPortalApi` expose standard `access` maps on catalogue offerings, product inventory rows, requests/events, portal incidents, approval rows, closure feedback, help articles and overview while preserving delegated app token/tenant grant enforcement layered before/after actor permissions. Work Plaza pages and widgets consume shared authorization metadata/access maps directly and preserve disabled-plugin behavior.

## Core kernel, platform, data administration and app-token policies

`src/Services/CorePolicies.php` contributes `core_setup`, `core_tenant`, `core_user`, `core_group`, `core_role_assignment`, `core_directory`, `core_security_audit`, `core_mail_account`, `core_mail_agent_setup`, `core_mail_agent`, `core_outbox`, `core_notification_settings`, `core_user_notification`, `core_i18n`, `core_platform`, `core_access_grant`, `core_app_grant`, `core_app_credential`, `core_app_token`, `core_app_call`, `data_admin_catalog`, `data_admin_resource`, `data_admin_option_list`, `data_admin_change` and `data_admin_audit` descriptors through `CoreModule`. Master-admin global rules, tenant-scoped own-workspace update/export, tenant-admin administration, privileged role assignment safeguards, service-account API-only restrictions, directory tenant matching, mail/outbox/i18n/platform gates and data-admin resource/option-list action gating delegate to `AuthorizationService` decisions and constraint hooks while existing services retain identity/safeguard and maker-checker domain validation.

`AppGrantService` resolves cross-app grant scopes, delegated app-token scopes and calling/provider audience through the shared `core_app_call` policy (with `denied_app_grant`, `denied_app_scope` and `denied_app_audience` reason codes) before provider actor-permission checks; `AppTokenService`, `AppCredentialService` and `AccessGrantService` use the same resolver. Data-admin catalog, resource and option-list payloads expose standard `access` maps; platform overview and module metadata expose `core_platform` access maps; platform, categories/data-management, mail, notification-settings, users, i18n and privacy admin pages consume the shared browser authorization helper directly.

## Governance lifecycle, compliance, privacy and audit policies

`src/Services/GovernancePolicies.php` contributes `governance_lifecycle` and granular `governance_lifecycle_policy/preview/run/approval/hold/stage1/stage2` descriptors, `governance_compliance` with framework/template/assessment/finding/schedule/obligation/clock/settings/audit descriptors, `governance_service_dossier`, `governance_evidence`, `governance_audit_ledger`, `governance_audit_source`, `governance_privacy_request`, `governance_privacy_restriction` and `governance_privacy_route` descriptors through `GovernanceModule` (with compatibility aliases such as `governance_assessment`, `governance_finding`, `governance_obligation` and `governance_privacy_requests`). Capability sets preserve the existing role separation: governance managers manage lifecycle/compliance settings and templates; risk managers manage risk/control/supplier assessments, findings, obligations and clocks without lifecycle or board approval authority; boards approve high residual risk and findings; reviewers review without board acceptance; auditors read/export the ledger; privacy officers manage DSRs, restrictions, exports and erasures; service owners access only owned service dossiers, assigned assessments and scoped obligation evidence. Finding owners/creators can edit owned findings, evidence owners acknowledge only their obligations, and lifecycle approvals deny self-decision while retaining service-level four-eyes ordering, hold overrides and evidence manifest integrity.

`DataLifecycleService`, `GovernanceComplianceService`, `GovernanceLedgerService` and `PrivacyRequestService` delegate decisions to `AuthorizationService` and expose standard `access` maps on lifecycle overviews/policies/holds/approvals/stage rows, compliance overviews/assessments/findings/obligations/schedules/dossiers, privacy request queue/detail, audit ledger payloads and module metadata. Governance lifecycle, compliance, service-dossier, audit and privacy pages plus assessment/finding/obligation modals consume the shared browser authorization helper directly; state transitions, legal-hold/erasure safeguards, approval-chain synchronization and tenant isolation remain in the domain services.

## Approval policy and strict four-eyes

`ApprovalPolicyService` (`src/Services/ApprovalPolicyService.php`) applies one rule across Sale Sail offers, Tiny Tickets changes, Tiny Tickets service requests/approval chains and Doc Drawer revisions:

- **Automatic sole-approver rule:** self-approval is blocked when another active human user is eligible to perform the same approval on the record and scope (effective permission/role assignment plus CI/queue/project/drawer/node scope, or matching the same approval-chain step principal such as role/group membership). If the actor is the only eligible approver, self-approval is allowed and audited (`selfApproved: true`, sole-approver metadata on events/activities/steps).
- **Not counted as peers:** inactive users, service/API-only accounts and platform principals above tenants. Effective capability is used rather than a hard-coded role name, so custom role combinations and scoped assignments are respected. Tenant administrators count as approvers when their role grants the relevant permission (for example `app:sale_sail:offers.approve`).
- **Per-tenant strict toggle:** `strictFourEyes` on the tenant (Administration -> Workspace settings, `PATCH /api/tenants/{id}`) always blocks self-approval, even when the actor is the sole eligible approver. It is exported/cloned with tenant bundles and defaults to off for new/existing tenants.
- **Decisions:** approval is the guarded action; rejecting/withdrawing your own request remains allowed. The requester-controlled self-approval opt-out on generic approval chains is removed/ignored.

## Cross-app grants are not roles

App manifests declare `exposedScopes` and cross-app `requestedGrants`; tenant administrators consent to those capabilities in **Administration -> Apps & plugins**. `AppGrantService` stores the decision in `app_grants.json` and audits grant changes/app calls in `app_grant_audit.json`.

- A grant describes what a calling app may ask a provider app for at the tenant boundary. It is **not** a user role and never replaces the acting user's role permissions, ownership or scoped assignment checks.
- Work Plaza consumes Tiny Tickets through `WorkPlazaApiClientInterface` / `TinyTicketsPortalApi` using its granted scopes plus the signed-in user's Tiny Tickets permissions (for example `service_requester`, approval and ticket permissions). Catalogue, service-request, approval, fulfilment, data-governance and CMDB roles stay owned by Tiny Tickets.
- Work Plaza-owned responsibilities use namespaced `app:work_plaza:*` roles: `app:work_plaza:offering_owner` grants `app:tiny_tickets:service_catalog.manageOwn` so an owner can view/create/edit/deactivate only catalogue items where `ownerId` is themselves (ownership cannot be reassigned; changes still follow data approval), and `app:work_plaza:product_manager` grants `app:work_plaza:products.manage` for tenant product/subscription inventory corrections including ghost-entry removal. Neither role grants approvals, fulfilment, CMDB access or cross-user request visibility. No compatibility aliases or duplicate Tiny Tickets permission names are planned.
- Sale Sail consumes Tiny Tickets customers, contacts and contracts through `SaleSailCustomerApiClientInterface` / `TinyTicketsCustomerApi` using its requested `customers:read/write` and `contracts:read/write` scopes plus narrow acting-user provider permissions (`app:tiny_tickets:customers.sale_sail.read` and `app:tiny_tickets:customers.sale_sail.transfer`). These provide only the scoped Sale Sail projection/transfer path and do not grant general Tiny Tickets Customers/Contracts UI access. Sale Sail roles stay namespaced: `app:sale_sail:sales_rep` (view/manage CRM records, direct CRM mail and narrow provider read), `app:sale_sail:sales_manager` (adds view-all/assignment, offer approval including wording/PDF review, transfer/reports plus narrow provider transfer), `app:sale_sail:inbound_agent` (`inbound.receive` only, intended for a `sale_sail_inbound` API token) and `app:sale_sail:mail_agent` (`mail.agent` only for external delivery). Sale Sail owner pickers/assignment are limited to active users holding `saleSail.salesRoles` (`sales_rep`/`sales_manager`). The CRM records themselves stay owned by Sale Sail until a fully checked lead is explicitly transferred.

## Identity providers and tenant namespace

Identity lookup/authentication is abstracted behind `UserDirectoryProviderInterface`:

- `LocalUserDirectoryProvider` - local password hashes in `secrets.json`.
- `LdapUserDirectoryProvider` - tenant LDAP/AD connection (simple bind + subtree search over LDAPS/StartTLS).
- `UserDirectoryManager` - selects the provider for a user/tenant, authenticates, looks up directory entries and enforces the namespace rules below.

`CredentialVerifier` (used by form login and HTTP/Apache Basic) delegates to `UserDirectoryManager`; controllers and domain services only see `AuthContextDTO`.

**One namespace per tenant:**

- **Local tenant** (no enabled directory connection): all accounts are local (`authSource: local`).
- **LDAP tenant** (a directory connection is enabled): every new tenant account - people, tenant administrators and service accounts alike - must come from LDAP (`authSource: ldap`, `externalId` DN, `directoryId`). Local tenant accounts are rejected on create/update, and provisioning verifies the DN actually exists in the directory (base-object lookup), so missing/unreachable entries are rejected.
- **Platform principals** (`core:platform_administrator` and compatibility `core:master_administrator`) are **not tenant users**: they live in the platform control plane (`tenantId: null`), are always local installation-level accounts, are excluded from tenant user lists/groups/CI ownership, and are created as separate global accounts. `core:platform_administrator` has `platform` scope and only receives tenant access through explicit `core:tenant_administrator` assignments (`tenant:<id>` or `all_tenants`); `core:master_administrator` is a temporary compatibility composition (`global` scope) with an effective all-tenants tenant-administrator grant. The tenant namespace rule applies only to tenant accounts.
- Tenant administrators in an LDAP tenant are normal LDAP-provisioned tenant users (not local accounts). Tenant administrators with `admin.auth` can configure and test the directory connection and switch their own tenant's backend; platform administrators with a tenant-administrator grant (or compatibility master administrators) can do so for the assigned tenant and alone appoint platform/tenant administrators. Tenant administrators can provision non-admin directory accounts in their assigned tenants.
- Bind passwords are encrypted at rest with AES-256-GCM using the application secret; only a sanitized config (`hasBindPassword`) is returned by the API.

The first-run wizard asks for **Authentication source: Local accounts or LDAP / Active Directory**. If LDAP is chosen, host/port/encryption/TLS verification/base DN/bind DN/bind password/user filter are stored for the first tenant; the first master administrator remains local.

**Switching backend after setup:** `POST /api/tenants/{id}/directory/backend` (`admin.auth` or master) accepts `{"backend":"ldap"}` (enables the stored directory connection; requires an existing configured directory) or `{"backend":"local","adminEmail":"...","adminPassword":"..."}` while the directory is enabled. Switching to local converts the selected active `tenant_administrator` account to `authSource: local` with a freshly hashed password and disables the directory connection; other LDAP-sourced accounts cannot sign in until re-provisioned locally.

## Service accounts and API-key-only access

Every account has:

- `accountType`: `person` (default) or `service`
- `apiOnly`: hard switch blocking all interactive authentication

Rules:

- Choosing `accountType: service` forces `apiOnly: true` and clears any password hash; it cannot be switched off while the account is a service account.
- An `apiOnly` / service account is rejected by `/api/auth/login`, HTTP/Apache Basic, LDAP bind and session establishment. It can authenticate only with `Authorization: Bearer tt_...` API tokens.
- In an LDAP tenant a service account is still provisioned from a directory entry (external DN), so the tenant has a single identity namespace; after provisioning it is switched to API-key-only access. In a local tenant it is a local passwordless tenant record. Platform administrators (including compatibility masters) live in the control plane above tenants and are never service accounts.
- Service accounts are ordinary tenant users defined by `accountType`/`apiOnly` flags only. If their roles and support-group membership qualify, they can be assigned incidents, act as routing candidates, own CIs and count as active group members; only interactive authentication is disabled.
- Tokens remain hashed in the user record; the plaintext token is shown once. Token types restrict capabilities: `full`, `mail_gateway` (`mail.agent`), `sale_sail_inbound` (`app:sale_sail:inbound.receive`), `ci_register` (`ci.register`), `ci_register_update` (`ci.register` + `ci.updateAny`).
- Service accounts can hold the same role assignments/scopes as people (for example `message_gateway @ tenant`, `ci_discovery @ tenant`).
- Active API-only service accounts can be selected as the actor for tenant-scoped **app service credentials** (`app_credentials.json`, Administration -> Apps & plugins). The credential adds an app identity + granted-scope subset and one-time client secret on top of the service account's roles; rotation/revocation invalidates outstanding delegated app tokens immediately. Credentials may alternatively be opt-in **actorless provider principals** (`actorless: true`) with no user row: they are explicit, least-privilege, manifest-allowlisted, tenant-grant/scope checked, audited as `actorType=app` and denied for user-owned operations; existing user-bound service accounts remain unchanged. See [`platform-shell.md`](platform-shell.md).

## API tokens

Any account can have hashed API tokens (managed from **Users & roles -> API tokens** by the user or an administrator). Tokens authenticate with `Authorization: Bearer tt_...`, are bound to the owning user's tenant and inherit the user's roles, optionally restricted by token type. Bearer-token requests do not need a session or CSRF token (tokens are not ambient browser cookies). Only the SHA-256 token hash, metadata and last-used timestamp are stored; the plaintext token is shown once at creation and never returned by user list/detail endpoints.


## LDAP group-to-role mapping and just-in-time provisioning

The per-tenant directory tree scope (`baseDn` + `userFilter`) defines the exact userbase the tenant may serve. Tiny Tickets does **not** bulk-import the directory: a directory user becomes a tenant user and customer contact only when they sign in or when an agent selects/logs a request for them. Tenants map AD/LDAP groups to tenant-scoped roles (`roleMappings`), with old mapped roles reconciled and manual roles preserved on each login. See [`customers.md`](customers.md) for full details, configuration fields and security notes.

**Refresh directory groups for existing users:** administrators do not need to wait for each user to sign in after an ACL or group membership change. `POST /api/tenants/{id}/directory/sync-groups` (and **Administration -> Authentication -> Refresh directory groups**) refreshes `directoryGroups`, profile attributes and mapped roles for active LDAP/AD users from the directory. Master administrators and the tenant's own administrators with `core:admin.users`, `core:admin.tenant` or `core:admin.auth` may run it; other users receive `403`. Each user stores `directoryGroupsSyncedAt` and `directoryGroupsSyncError`; a failed lookup records the validation/transport error and keeps the last known groups and last successful sync timestamp. The API returns processed/synced/failed counts, per-user `errors` and a `groupSync` summary, which is also exposed in directory configuration and platform authentication overview. Directories that are missing or disabled return `409 directory_not_configured`.


## Directory-mapped contact attributes

Per-tenant LDAP / Active Directory configuration can map directory attributes to user contact fields:

| Field | Default LDAP attribute |
| --- | --- |
| Job title | `titleAttribute` -> `title` |
| Phone | `phoneAttribute` -> `telephoneNumber` |
| Location / office | `locationAttribute` -> `physicalDeliveryOfficeName` |

These are configured alongside name/email/unique-id attributes in the tenant directory form. Authenticated LDAP logins refresh these fields when present, and newly provisioned directory users copy them into their local contact record. Local accounts can edit phone and location directly in **Users & roles**.
