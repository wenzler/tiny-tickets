# Shared scoped resources and typed app settings

Milestone 11 (#86) adds two reusable framework layers so apps stop copying horizontal CRUD/query/authorization and settings-document mechanics. Domain workflows, routes, DTO shapes and persisted settings files remain app-owned.

## Scoped resource authoring contract

Apps declare resources with `TinyTickets\Resources\ScopedResourceDefinition` (register through a runtime provider's `scopedResources()` or runtime `$app->scopedResources->register($definition)`). Core `ScopedResourceService` (`$app->scopedResourceService`) uses the existing `AuthorizationService` decision engine and adds standard CRUD/query mechanics:

- **Metadata**: `id`, `entityType`, optional `policyType` (existing authorization policy object type), `operations`, and operation `permissions` (`['read' => '...', 'update' => '...']`) when no domain policy object type is registered.
- **Scopes**: `scopeKinds` (`tenant`, `owner`, `queue`, `ci`, `project`, `drawer`, `team` over shared kernel Teams & groups) and optional `scopeFields` overriding object field names. `tenant` is always enforced first (cross-tenant rows never leak); owner matches acting-user id fields; queue/CI/project/drawer/team match scoped role assignments through `AuthContextDTO::allowsScoped()` and the operation permission; team uses `teamId`/`teamIds` object fields by default. Tenant-wide capability grants bypass narrower scope filters; missing permissions never widen access.
- **Query**: `filters` (`field path` for exact/list match or closure `(row,value,ctx)`), `searchFields`, allowed `sorts` (`field path` or closure), `defaultSort`/`defaultOrder`, `defaultLimit`/`maxLimit`. `list()` validates and applies filters, search, deterministic sorting (id tie-breaker) and pagination, returning `{items,total,limit,offset,sort,order,access}` with standard capability access maps.
- **Guards and versions**: `can`, `accessMap`, `capabilityMap`, `guard`, `find`, `checkVersion` (`409 version_conflict`, `details.currentVersion`) and `prepareUpdate` (guard + optimistic version + mutable-field whitelist).
- **Hooks**: optional `objectBuilder` maps a row to its policy object; optional `loader(ctx, params)` provides rows when no preloaded array is supplied.

Example:

```php
$app->scopedResources->register(new ScopedResourceDefinition(
    id: 'widgets', entityType: 'widget', appId: 'my_app',
    operations: ['read', 'update'],
    permissions: ['read' => 'app:my_app:widget.read', 'update' => 'app:my_app:widget.manage'],
    scopeKinds: ['tenant', 'owner', 'queue'],
    filters: ['status' => 'status', 'assigneeId' => 'assigneeId'],
    sorts: ['title' => 'title', 'updatedAt' => 'updatedAt'],
    defaultSort: 'updatedAt', defaultOrder: 'desc', defaultLimit: 25, maxLimit: 100,
    searchFields: ['title', 'status'],
));
$page = $app->scopedResourceService->list($definition, $ctx, ['status' => 'open', 'sort' => 'title', 'limit' => 20, 'offset' => 0], $rows);
```

### Migrated paths and incremental adoption

- Shared tasks (`TaskService::list`) and approvals (`ApprovalService::list`) now use the `tasks`/`approvals` scoped resource definitions for validated filters, sorting, pagination and scoped access, keeping existing response keys and parent checks.
- Other high-duplication resources (Work Plaza inventory/requests, Sale Sail leads/offers, Tiny Tickets views) can be migrated incrementally by registering a definition, using `ScopedResourceService::list`/`accessMap`/`prepareUpdate`, and keeping existing controllers/DTO projections. No persisted data or route format changes are required.

## Typed app settings contract

Providers declare settings with `TinyTickets\Settings\AppSettingsDefinition` returned from `appSettings(App $app)` (or runtime `$app->appSettings->register($definition)`). Core `AppSettingsService` (`$app->appSettings`) owns load/save, validation, encryption/write-only summaries, permissions, audit, read-only rejection and transfer export/import policy:

- **Schema fields**: `type` (`string`, `bool`, `int`, `float`, `string_list`, `enum`, `object`), `default`, `required`, `min`/`max`, `options`, `validate` closure and optional `storage_key` mapping to preserve the existing JSON document shape.
- **Secrets**: `encrypted: true` values are encrypted with the installation app secret at rest; `write_only: true` values are never returned. Public summaries only expose `has<Field>` booleans and readable typed values; audit/export never contain secret or write-only values.
- **Permissions**: `permissions` (`read`/`manage`) and/or an `authorize` closure (for example delegating to domain policy checks). Read-only deployments reject saves with `403 read_only`.
- **Validation/audit**: typed validation + optional field validators, `customValidator(doc,input,ctx,current): errors`, `audit` boolean, core `settings.updated` domain audit entry (changed field names + sanitized public values), optional `auditSink` closure for domain audit trails.
- **Transfer policy**: `exportPolicy` (`include`, `exclude`, or whitelist of field names). `export()` omits non-exported, write-only and encrypted fields; `import()` respects the same allow-list, supports dry-run and preserves defaults for non-exported fields.
- **Metadata**: optional `formFields`/`metadata` for admin form/API descriptors; `$app->appSettings->formMetadata($id)` returns schema metadata without values.

### Migrated settings

`governance_settings.json` (previously managed ad hoc by `GovernanceComplianceService`) now uses the `governance_settings` typed definition (`enabledOptionalFrameworks` string list, optional-framework validation, governance compliance permissions, audit and export/import policy). The persisted JSON shape (`version`, `enabledOptionalFrameworks`, `updatedAt`, `updatedBy`, `updatedByName`), API response shape and governance audit events remain unchanged. Other custom settings documents (notification bindings, Sale Sail mail settings, remote provider endpoints) can migrate incrementally without changing their file formats; if a future migration changes a persisted shape, add an offline `bin/migrate-*` script rather than runtime compatibility code.
