# Design vision and contributor direction

Tiny Tickets is a self-hosted ITSM and service-product workspace built as a **modular monolith with a dependency-free PHP core** and a vanilla ES-module browser UI. This is the direction guide for humans and AI contributors deciding **where code belongs and which shared mechanism to use** before opening implementation details. Detailed contracts stay in the canonical docs linked below; the role, visibility and authorization model has its own companion guide: [`authorization-layering.md`](authorization-layering.md).

## Non-negotiable direction

1. **The tenant is a legal and physical isolation boundary.** Tenant records, blobs, archives, jobs, mail queues, app namespaces and audit state live in one tenant's isolated volume. Every query and mutation is tenant-scoped; cross-tenant ids are treated as missing or forbidden, never as a shared lookup. The platform control plane sits above tenants and enters tenant data only through an explicit tenant-administrator grant.
2. **Role-serving product model.** Features must serve a real role responsibility and a question that role needs answered. Product/role/view fit, gaps and decisions live in [`product/application-model.json`](product/application-model.json) and [`product/design-guide.md`](product/design-guide.md); components own a clear responsibility and state what they do not own.
3. **Modular monolith, not a central switchboard.** A management area owns its forms, data-driven rules, repository contract, service, controller, module descriptor and frontend descriptor. Shared registries compose modules, metadata, permissions, events, storage and navigation. Adding an app or capability should not require editing a giant route table or page switchboard.
4. **Data-driven configuration.** Process vocabularies and roles live in `config/itsm/*.json`, forms in `config/forms/*.json`, app deployment contracts in `config/plugins.json`. Controlled values use managed option lists with server-side validation; base entries are immutable and tenant entries are additive/relabelable/deactivatable.
5. **Current-generation data only.** Persisted formats are current. When a format changes, add an explicit offline migration under `bin/` that rewrites existing data; do not teach runtime repositories/services to read or heal old formats.
6. **Generic domain objects plus provider adapters.** Core renders, queues, stores and exposes APIs. Remote feeds, SMTP/IMAP, retries, scheduling and background reconciliation belong to external agents/workers (for example `bin/mail-agent`, CI discovery plugins, webhook workers). Integrations translate payloads through provider interfaces and call API contracts.
7. **Security and privacy are baseline.** Deny by default, tenant and scope checks on the server, additive role permissions, explicit scopes, requester-vs-staff separation, field-level redaction, allow-listed attachments, hashed tokens, encrypted write-only secrets and an auditable access path. The browser only hides or disables controls; it is never the security boundary.
8. **Complete feature lifecycle.** A feature is not done until its validation, permissions/scope checks, tenant isolation, read-only behaviour, audit/timeline, demo exposure where useful, tenant export/import/clone, cascade deletion, offline migration if needed, docs and tests are covered.
9. **Honest boundaries.** Keep the core small and explicit. Do not imply that Tiny Tickets is an enterprise universal IAM, policy engine, distributed runtime or integration platform; [`authorization-layering.md`](authorization-layering.md#where-enterprise-systems-still-need-deeper-universal-layering) records where an enterprise deployment still needs deeper layering above these primitives.

## Built-in app vs plugin/app contribution

All platform apps use the same manifest, enablement, storage, lifecycle and authorization contracts. The distinction is packaging and trust, not a second plugin API.

| Concern | Built-in app | Plugin/app contribution |
| --- | --- | --- |
| Identity and packaging | Entry in `config/plugins.json` with `builtIn: true`; signed with the repository and shipped in `src/Apps/*AppProvider.php` / `src/Modules/*Module.php`. | Same manifest shape with `builtIn` omitted/false and a declared `runtimeProvider` class implementing `AppRuntimeProviderInterface`; deployed by an operator with the core. External plugin loading and remote frontend hosting are not implemented yet. |
| Manifest contract | `id`, `kind`, `label`/brand, version, entry route, rail/sidebar metadata, `moduleIds`, `frontendModules`, `apiPrefixes`, `manifest` (`apiVersion`, `authModel`, `runtime`, `exposedScopes`, `requestedGrants`, actorless operations), `storage`, `frontend`, `api`, `provides`, `requires`, `events`, optional `adminSections`, `runtimeProvider`. | Same fields; the manifest is the deployment contract. Do not invent a parallel app registry or hard-code plugin ids in core services. |
| Runtime ownership | Provider extends/uses `AbstractAppRuntimeProvider`: `documents()`, `modules()`, `serviceDefinitions()`, `operations()`, `domainEvents()`, `scopedResources()`, `appSettings()`, repository/support/domain/governance registration, archive/privacy providers, transfer sections and purge hooks. | Same provider interface. Compose services through `serviceDefinitions()` and modules through `modules()`; state dependencies explicitly and avoid cross-app service/repository injection. |
| Storage | App-owned tenant documents declared in `documents()` (`AppDocumentDefinition`) so JSON/SQLite/PostgreSQL routing, layout migration, deletion, archive and transfer metadata agree. Blobs use the tenant/app blob namespace. | Same. Never share another app's JSON document, SQL table or blob path; integrate through provider operations, contracts or owned projections/events. |
| API and cross-app calls | Declare `AppProviderOperation` entries from `operations()` for local and `/{provider}/{operation}` HTTP dispatch; enforce app grants, scopes, audience and actor rules in the dispatcher. Consumers depend on shared client interfaces (`Local*Client`/`Http*Client`). | Same operation contract and provider/consumer scopes. Cross-app grants are tenant capability ceilings, **not** roles, and never replace the acting user's permissions/ownership. |
| Domain events | Publish typed events and declare event/notification/audit projections via `domainEvents()`/`DomainEventPipeline`. | Same. Use event projections for notifications/audit; never query another app's repository to build a notification. |
| Resources, settings and data admin | Register `ScopedResourceDefinition` for reusable scoped CRUD/query/access/version helpers, `AppSettingsDefinition` for typed settings, and `DataAdminContributorInterface` for editable option lists/resources watched by maker-checker and audit. | Same. Reuse these registries instead of reimplementing filters, pagination, version conflicts, permissions or audit. |
| Frontend | Lazy page module descriptor in `public/assets/js/modules/*.js`, registered in the frontend module registry; pages use `dataSource`, shared shell/components, `FormRenderer`, decorators and i18n catalogs. | Same descriptor contract (`id`, routes, nav, optional app/admin sections). All network calls go through `dataSource`/`http`; never touch storage or server internals. |
| Tenant lifecycle | Files, transfer sections/handlers, archive/privacy providers and deletion lists are provider-owned; `TenantTransferService` and `TenantDeletionService` orchestrate providers. | Same. New persisted files and entities must be included in blueprint/full export, import/clone remapping, cascade deletion, archive/privacy where applicable, and offline migration if the format changes. |
| Authorization | Contribute an authorization policy descriptor through `AuthorizationPolicyContributorInterface::authorizationPolicy()`; use `AuthorizationService` decisions, standard `access` maps, `ScopedResourceService`, `FieldAccessService` and shared team/group principals. | Same. Define namespaced permissions/roles, explicit object operations and scopes; keep domain workflow constraints in service/policy hooks, not in a parallel role matrix. |

### Where to look first

| Need | Canonical mechanism | Start with |
| --- | --- | --- |
| App manifest, enablement, grants, operations | `config/plugins.json`, `PluginCatalog`, `AppRuntimeProviderInterface`, `ProviderOperationRegistry`/`ProviderOperationDispatcher` | [`platform-shell.md`](platform-shell.md), [`architecture-modules.md`](architecture-modules.md), [`api-contract.md`](api-contract.md) |
| Module routes and metadata | `ModuleInterface`, `ModuleRegistry`, `AuthorizationPolicyContributorInterface` | [`architecture-modules.md`](architecture-modules.md) |
| Forms, vocabularies, options, data administration | `FormRegistry`, `ItsmConfig`, `DataAdminContributorInterface`/`DataAdminRegistry`, `DataListService` | [`architecture-modules.md`](architecture-modules.md), [`itsm-modules.md`](itsm-modules.md) |
| Storage, lifecycle, backup/transfer, deletion | `AppDocumentDefinition`, `JsonFileStore`/repositories, `TenantStorageRouter`, `TenantTransferService`, `TenantDeletionService` | [`storage.md`](storage.md), [`tenant-transfer.md`](tenant-transfer.md) |
| Roles, scopes, visibility and object authorization | `AuthorizationPolicyRegistry`, `AuthorizationService`, `AccessGrantService`, `FieldAccessService`, `ScopedResourceService` | [`authorization-layering.md`](authorization-layering.md), [`roles-and-directory.md`](roles-and-directory.md), [`authorization-hardening.md`](authorization-hardening.md), [`scoped-resources-and-settings.md`](scoped-resources-and-settings.md) |
| Scoped CRUD/query helpers and typed settings | `ScopedResourceDefinition`/`ScopedResourceService`, `AppSettingsDefinition`/`AppSettingsService` | [`scoped-resources-and-settings.md`](scoped-resources-and-settings.md) |
| Event, notification and audit projections | `DomainEventPipeline`, `DomainEventDefinition`, `NotificationDefinition`, `AuditProjectionDefinition` | [`domain-events.md`](domain-events.md) |
| Cross-app provider contract, federation and hardening | `AppProviderOperation`, `AppGrantService`, `ProviderApiContract`, `FederationPeerService`, `ExternalReferenceService`, `RemoteProviderClient`, `ProviderHttpPolicy`/`ProviderHttpExecutor`, `AppContractRegistry` | [`platform-shell.md`](platform-shell.md), [`api-contract.md`](api-contract.md), [`api/bot-actors.md`](api/bot-actors.md) |
| Accessing another app | Provider operation/contract, explicit `requires`/`requestedGrants`, local or HTTP client adapter | [`platform-shell.md`](platform-shell.md) |
| Frontend shell, forms, tables, design tokens | `renderShell`, `dataSource`, `FormRenderer`, shared templates/components/decorators, `tt-*` tokens | [`design-system.md`](design-system.md), [`i18n.md`](i18n.md) |
| Tests | PHP integration/domain suite, DOM jsdom suite, i18n and OpenAPI checks | [`../tests/run.php`](../tests/run.php), `tests/dom/`, `npm run test:all` |

## Role, visibility and authorization in one page

The detailed model is in [`authorization-layering.md`](authorization-layering.md). The short version:

- **Identity and tenant first.** `AuthContextDTO` carries the active tenant, actor kind, token abilities, delegated app identity/scopes and role assignments. Every repository/query is tenant-scoped before any role or object check.
- **Capabilities are additive.** Roles in `config/itsm/*.json` grant permissions; `$ctx->can()`/`$ctx->tenantCan()` test effective capabilities. There are no implicit deny rules. Role ids must be exact canonical namespaced ids; retired pre-namespacing role names are rejected at runtime and migrated offline where needed.
- **Scoped assignments narrow authority.** `{role, scopeType, scopeId}` supports `platform`, `all_tenants`, `tenant`, `queue`, `ci`, `project`, `drawer`, `team` and bounded `admin_area`. Scoped assignments never widen tenant authority. Shared kernel Teams & groups (`groups.json`, `/api/groups`, `config/forms/team.json`) are the tenant team/group record; `team` assignments reference an existing active group (managers are scoped role assignments), with no duplicate team store.
- **Object decisions are deny-by-default.** Policy contributors declare object types, operations, required permissions/scopes, role grants, ACL/ownership/constraint hooks and visibility. `AuthorizationService` evaluates them in a fixed precedence and returns stable reason codes; services expose standard boolean `access`/`accessMap` decisions and the security catalog drives the browser helper.
- **Read, work and administer are separate.** Domain policies decide visibility and edit/work/admin actions separately; managers get explicit `viewAll` or scoped manager authority, never accidental admin from an owner/team assignment. Field facets (`FieldAccessService`) then redact sensitive columns/attributes on visible objects.
- **Apps call contracts, not each other's stores.** Cross-app grants/scopes are ceilings; provider operations enforce audience, grant, scope, actorless deny-by-default and tenant isolation. Install-to-install federation adds explicit trusted peer records/bindings, versioned provider API v1 negotiation, bounded gateway idempotency/preconditions and explicit external references with minimal incident projections; separate installations never share databases or repositories. Events and owned projections remain the integration path.
- **Audit and lifecycle close the loop.** Auth/attachment/data/domain audit, Governance ledger sources, access events, read-only rejection, export/clone/import remapping and cascade deletion are part of the feature contract.

## Honest platform boundaries

- The current runtime is a **single modular PHP backend** serving in-shell app frontends. Install-to-install app federation and the versioned provider API v1 contract (#87) are implemented: explicit connected-installation peer trust/credentials, `/api/provider/v1` negotiation/handshake/idempotency/preconditions, cross-install external references and scoped incident provider operations run between separate databases over hardened HTTP transports only. Manifest-driven remote frontends (#88), cross-install user identity federation/SSO (#89), stateless multi-frontend sessions/rate-limit coordination, HA/read-replica topology and shared object-storage adapters (#90) remain 3.x deployment work beyond the current primitives.
- The policy resolver is a **deterministic in-process capability + scoped-assignment + object-hook engine**. It is not a general ABAC/ReBAC policy language or an external policy decision point; the enterprise layering needed above it is listed in [`authorization-layering.md`](authorization-layering.md#where-enterprise-systems-still-need-deeper-universal-layering).
- Cross-app integration is local/HTTP provider calls, versioned install-to-install federation and a tenant event outbox/inbox. A fleet of isolated external integration workers, exactly-once bus semantics and runtime sandboxing remain external infrastructure concerns.
- Built-in Skywriter (#77; stage 1 complete #91–#99) follows the same app manifest/registry/storage/authorization/lifecycle contracts and keeps external infrastructure reconciliation outside core; stage 1 vs M2 boundaries and the hand-off checklist live in [`skywriter.md`](skywriter.md).
- Shared kernel Teams & groups already own tenant identity/membership/ACL principals; Tiny Tickets support-queue routing and mail bindings are an app overlay. Do not reintroduce a second team store or overload routing fields into kernel team identity.

## Contributor dos and don'ts

**Dos**

- Declare persisted ownership in provider `documents()`, then wire transfer/import/clone/deletion/archive/privacy and tests together.
- Add permissions/roles in `config/itsm/`, option lists through data-admin contributions, forms in `config/forms/`, app deployment facts in `config/plugins.json`.
- Use `AuthorizationService` decisions, `ScopedResourceService` query/version helpers, `AppSettingsService` for typed settings and `DomainEventPipeline` for events/notifications/audit.
- Return standard `access`/`accessMap` maps and explicit `fieldAccess`/`redactedFields`; make list queries, counts, filters, exports and downloads enforce the same predicate as detail reads.
- Write stable error codes and validation details (`422 validation_failed` with `details.fields`, `403 forbidden`, `404` for missing/out-of-scope tenant records, `409` state/conflict codes, `403 read_only`) and add PHP + DOM tests including permission, tenant isolation and lifecycle paths.
- Keep copy translatable (en/de/ru) through stable keys and data-driven form labels; escape all dynamic UI text.

**Don'ts**

- Do not add a global/shared tenant store, cross-tenant query shortcut, or read another app's JSON/SQL repository/table.
- Do not add runtime readers for old data generations or ad-hoc compatibility shims; write an offline migration script.
- Do not hard-code role names, permissions, controlled option values or app prefixes in services/pages when config/registries exist.
- Do not invent a central admin switchboard, route table, permission matrix or frontend page map; contribute through module/runtime/frontend registries.
- Do not use browser checks as enforcement, embed object ACL logic in pages, or return raw secrets/tokens/password hashes/internal notes beyond visibility boundaries.
- Do not treat a tenant app grant, team membership, owner match or UI permission flag as a replacement for the actor's server-side capabilities and object policy; do not use a scoped manager grant as an implicit tenant-wide admin.
- Do not leave lifecycle, migration, audit, docs, i18n or tests as follow-up work for a shipped feature.

## Feature and app checklist

1. **Model first.** Map the role responsibility, product-model capability/gap, objects, lifecycle and boundaries.
2. **Contract and permissions.** Define namespaced permissions/roles, object policy operations, scope kinds/fields, visibility hooks, field facets, read-only behavior and error codes in config/services.
3. **Backend ownership.** Implement DTO/contract/repository under the owning runtime provider; declare `documents()`, `modules()`, `serviceDefinitions()`, `operations()`, `domainEvents()`, `scopedResources()` and `appSettings()` as needed.
4. **Lifecycle.** Wire tenant export/import/clone, forfeiture/remapping, cascade deletion, archive/privacy/governance contributions, migration script for persisted format changes and demo seeding where it showcases the capability.
5. **Frontend.** Add frontend module descriptor/routes/nav, page using `dataSource` and shared shell/table/form/decorator helpers, standard `access` maps, i18n keys and accessible `data-*` hooks.
6. **Verify.** Add PHP + DOM tests for happy paths, validation boundaries, permissions, scopes/teams, tenant isolation, transfer/clone/delete; run `npm run test:all`, `git diff --check`; update `README.md`/feature docs/product model; commit and push; update the GitHub issue/milestone.
7. **When building a plugin/app boundary**, also verify manifest-gated enablement, provider/consumer grants/scopes, event projections, secret redaction, disabled-app degradation and remote-client parity.

## Milestone 9 as an increment on Milestone 11

Milestone 11 delivered the shared framework contracts (`AppDocumentDefinition`/`transfer engine`, `AppProviderOperation`/dispatcher/remote client, service registry/cross-app contracts, `DomainEventPipeline`, `ScopedResourceDefinition`/`AppSettingsDefinition`). Milestone 9 is therefore reworked as an **increment**, not a parallel framework:

- **#70 (implemented)** extends the existing shared kernel Teams & groups with an explicit `team` assignment scope/manager seam and `ScopedResourceDefinition` team support; no duplicate `teams.json`.
- **#71 (implemented)** gives Sale Sail records a shared-team reference, ownership/collision visibility and explicit mail sharing modes on `AppSettingsDefinition`, using team-scoped policy predicates; shared-team views remain read-only for colleagues while owners/managers work, and `owner_only`/`team_shared`/`tenant_view_all` apply consistently to threads, messages, attachments and linked cards with typed audit.
- **#72 (implemented)** makes Doc Drawer drawer administration scope-explicit: tenant-wide admin stays intentional, while team-owned drawers, team/drawer-scoped admin and approval eligibility stay inside that scope and node ACL ceilings.
- **#73 (implemented)** adds app-filtered `DataAdminRegistry` catalog views/API, `meta.appDataAdmin` metadata and `#/data?app=<appId>` over the existing registry, maker-checker and audit flow.
- **#74** delivered this guide plus [`authorization-layering.md`](authorization-layering.md), linked from `AGENTS.md` and the docs index.
- **#75 (implemented)** trims `README.md` into a concise entry point (~110 lines) with a documentation index and moves unique detail into owning docs (`feature-overview.md`, `storage.md`, `itsm-modules.md`, `mail-agent.md`, `api/endpoint-notes.md`, `install.md`, `architecture-modules.md`, `security.md`, `testing.md`) without losing information.
- **#76 (implemented)** documents Sale Sail mail examples and the role/visibility matrix aligned with #71 in [`sale-sail-mail.md`](sale-sail-mail.md), with PHP/DOM tests and demo team/sharing-mode fixtures.

GitHub issues and [`product/application-model.json`](product/application-model.json) carry the current-state decisions and acceptance criteria for each item.
