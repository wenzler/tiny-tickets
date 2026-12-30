<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Declarative Doc Drawer AppModel (#146): drawers, folder/page/file nodes,
 * revisions, comments, snapshot manifests, files/uploads, templates,
 * connectors, archive/restore and ACL methods, role pack, context provider
 * declarations, screens/custom slots and generated routes.
 */
final class DocDrawerAppModel
{
    /** @param callable(string,string,string): mixed $handler */
    public static function definition(callable $handler): array
    {
        $scopes = ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'drawer'];
        $actors = ['user', 'service_account', 'delegated_app'];
        $field = static function (string $name, string $type = 'string', array $meta = []): array {
            if (!isset($meta['label'])) {
                $meta['label'] = ucfirst(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name) ?? $name)));
            }
            return ['name' => $name, 'type' => $type, 'metadata' => $meta];
        };
        $fields = static function (array $list) use ($field): array {
            $out = [];
            foreach ($list as $key => $value) {
                if (is_array($value)) {
                    $name = is_string($key) ? $key : (string) ($value['name'] ?? '');
                    unset($value['name']);
                    $out[] = $field($name, (string) ($value['type'] ?? 'string'), is_array($value['metadata'] ?? null) ? $value['metadata'] : array_diff_key($value, ['type' => true]));
                } elseif (is_string($value)) {
                    $name = $value;
                    $type = in_array($name, ['archived', 'restricted', 'inheritAccess', 'canEdit', 'canManage', 'canViewRestricted', 'canReview', 'canPublish', 'canSave', 'includeInactive', 'download', 'ok', 'deleted', 'isOwner', 'isMember'], true)
                        ? 'boolean'
                        : (in_array($name, ['total', 'position', 'sizeBytes', 'revisionNumber', 'limit', 'offset', 'maxBytes', 'effectiveMaxBytes', 'maxPageBytes', 'maxDiagramBytes'], true)
                            ? 'integer'
                            : (in_array($name, ['createdAt', 'updatedAt', 'archivedAt'], true) ? 'datetime' : 'string'));
                    $out[] = $field($name, $type);
                }
            }
            return $out;
        };
        $json = ['type' => 'json'];
        $query = static function (array $filters = [], array $search = [], array $sorts = [], ?string $defaultSort = null, string $defaultOrder = 'desc', int $defaultLimit = 100, ?array $scopeKinds = null) use ($scopes): array {
            $cleanFilters = [];
            foreach ($filters as $name => $fieldName) {
                $cleanFilters[$name] = is_array($fieldName) ? $fieldName : ['field' => (string) $fieldName, 'operators' => ['eq', 'in']];
            }
            return [
                'filters' => $cleanFilters,
                'search' => array_values($search),
                'sorts' => array_values($sorts),
                'defaultSort' => $defaultSort,
                'defaultOrder' => $defaultOrder,
                'defaultLimit' => $defaultLimit,
                'maxLimit' => 100,
                'scopeKinds' => $scopeKinds ?? $scopes,
            ];
        };
        $method = static function (string $objectId, string $operation, string $httpMethod, string $path, string $capability, string $kind, array $extra = []) use ($handler, $scopes): array {
            $upper = strtoupper($httpMethod);
            $base = [
                'operation' => $operation,
                'httpMethod' => $upper,
                'path' => $path,
                'handler' => $handler($objectId, $operation, $kind),
                'capability' => $capability,
                'scopeKinds' => $extra['scopeKinds'] ?? $scopes,
                'metadata' => ['target' => 'provider', 'mutating' => in_array($upper, ['POST', 'PATCH', 'PUT', 'DELETE'], true) && !in_array($kind, ['download.content', 'download.manifest_pdf', 'download.manifest_bundle'], true)],
            ];
            if (isset($extra['query'])) $base['query'] = $extra['query'];
            if (isset($extra['action'])) $base['action'] = $extra['action'];
            return $base;
        };
        $objectId = static fn (string $name): string => 'app:doc_drawer:' . $name;

        $capabilities = [
            ['id' => 'app:doc_drawer:drawer.view', 'label' => 'View Doc Drawer content', 'description' => 'Read accessible drawers, nodes, published pages, comments, files and manifests.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:doc_drawer:drawer.edit', 'label' => 'Edit Doc Drawer content', 'description' => 'Create and edit pages, folders, files and revisions within drawer/team scope.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:doc_drawer:drawer.review', 'label' => 'Review Doc Drawer pages', 'description' => 'Review submitted revisions and request changes.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:doc_drawer:drawer.publish', 'label' => 'Publish Doc Drawer pages', 'description' => 'Approve and publish revisions and create signed snapshot manifests.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:doc_drawer:drawer.manage', 'label' => 'Manage Doc Drawer spaces', 'description' => 'Create/configure drawers, manage ACLs, archive/restore, templates and connectors.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:doc_drawer:drawer.comment', 'label' => 'Comment on Doc Drawer pages', 'description' => 'Add, reply to, resolve and delete page comments within drawer scope.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:doc_drawer:drawer.workflow', 'label' => 'Run Doc Drawer revision workflow', 'description' => 'Submit, withdraw, approve, reject and publish revisions within drawer scope.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:doc_drawer:drawer.manifest', 'label' => 'Manage Doc Drawer manifests', 'description' => 'Create, PDF-attach, sign and revoke immutable snapshot manifests within drawer scope.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
        ];
        $allCaps = array_column($capabilities, 'id');
        $readerCaps = ['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.comment'];
        $authorCaps = ['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.comment', 'app:doc_drawer:drawer.workflow'];
        $reviewerCaps = ['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.review', 'app:doc_drawer:drawer.comment', 'app:doc_drawer:drawer.workflow'];
        $publisherCaps = ['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.review', 'app:doc_drawer:drawer.publish', 'app:doc_drawer:drawer.comment', 'app:doc_drawer:drawer.workflow', 'app:doc_drawer:drawer.manifest'];
        $mappings = [
            'core:master_administrator' => ['roleId' => 'app:doc_drawer:tenant_admin', 'scopeType' => 'tenant'],
            'core:tenant_administrator' => ['roleId' => 'app:doc_drawer:tenant_admin', 'scopeType' => 'tenant'],
            'core:platform_administrator' => ['roleId' => 'app:doc_drawer:tenant_admin', 'scopeType' => 'tenant'],
            'app:doc_drawer:drawer_reader' => ['roleId' => 'app:doc_drawer:drawer_reader', 'scopeType' => 'tenant'],
            'app:doc_drawer:drawer_author' => ['roleId' => 'app:doc_drawer:drawer_author', 'scopeType' => 'tenant'],
            'app:doc_drawer:drawer_reviewer' => ['roleId' => 'app:doc_drawer:drawer_reviewer', 'scopeType' => 'tenant'],
            'app:doc_drawer:drawer_publisher' => ['roleId' => 'app:doc_drawer:drawer_publisher', 'scopeType' => 'tenant'],
            'app:doc_drawer:drawer_admin' => ['roleId' => 'app:doc_drawer:drawer_admin', 'scopeType' => 'tenant'],
        ];
        $rolePacks = [[
            'id' => 'app:doc_drawer:role_pack.core',
            'label' => 'Doc Drawer roles',
            'version' => '2026.12',
            'description' => 'App-owned Doc Drawer reader/author/reviewer/publisher/admin capability roles with tenant/team/drawer scopes and a derived non-assignable tenant administrator.',
            'metadata' => [
                'capabilityRoleMappings' => $mappings,
                // Every authenticated user can reach coarse view routes; DrawerAccessService
                // enforces actual drawer visibility and row/ACL scope.
                'defaultRoleMapping' => ['roleId' => 'app:doc_drawer:drawer_reader', 'scopeType' => 'tenant'],
            ],
            'roles' => [
                'app:doc_drawer:drawer_reader' => [
                    'id' => 'app:doc_drawer:drawer_reader', 'label' => 'Drawer Reader',
                    'description' => 'Reads documents and files in assigned restricted drawers; tenant-public drawers are readable by every tenant user.',
                    'capabilities' => $readerCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 14, 'color' => 'secondary', 'landingRoutes' => ['doc_drawer' => '/drawer']],
                ],
                'app:doc_drawer:drawer_author' => [
                    'id' => 'app:doc_drawer:drawer_author', 'label' => 'Drawer Author',
                    'description' => 'Creates and edits draft documents, uploads files and images in assigned drawers.',
                    'capabilities' => $authorCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 24, 'color' => 'success'],
                ],
                'app:doc_drawer:drawer_reviewer' => [
                    'id' => 'app:doc_drawer:drawer_reviewer', 'label' => 'Drawer Reviewer',
                    'description' => 'Reviews submitted document revisions and requests changes or comments in assigned drawers.',
                    'capabilities' => $reviewerCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 28, 'color' => 'info'],
                ],
                'app:doc_drawer:drawer_publisher' => [
                    'id' => 'app:doc_drawer:drawer_publisher', 'label' => 'Drawer Publisher',
                    'description' => 'Creates and edits drafts, reviews submissions and approves/publishes documents and manifests in assigned drawers.',
                    'capabilities' => $publisherCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 33, 'color' => 'primary'],
                ],
                'app:doc_drawer:drawer_admin' => [
                    'id' => 'app:doc_drawer:drawer_admin', 'label' => 'Drawer Admin',
                    'description' => 'Owns a Doc Drawer space: manages drawer settings, pages, files, access, templates, connectors and approvals of restricted content.',
                    'capabilities' => $allCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 36, 'color' => 'danger'],
                ],
                'app:doc_drawer:tenant_admin' => [
                    'id' => 'app:doc_drawer:tenant_admin', 'label' => 'Doc Drawer tenant administrator',
                    'description' => 'Derived administrator binding for tenant administrators; not directly assignable.',
                    'capabilities' => $allCaps,
                    'allowedScopes' => ['tenant', 'all_tenants', 'platform', 'global'],
                    'allowedActorKinds' => ['user', 'service_account'],
                    'metadata' => ['assignable' => false, 'rank' => 50, 'color' => 'primary'],
                ],
            ],
        ]];

        $attributes = [
            ['id' => 'app:doc_drawer:attr.actor.team_ids', 'label' => 'Doc Drawer actor teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.actor.member_teams', 'label' => 'Doc Drawer member teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.actor.manager_teams', 'label' => 'Doc Drawer managed teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.actor.drawer_ids', 'label' => 'Accessible drawer ids', 'namespace' => 'resource', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.actor.drawer_roles', 'label' => 'Active drawer roles', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.drawer.id', 'label' => 'Active drawer id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.drawer.key', 'label' => 'Active drawer key', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.drawer.visibility', 'label' => 'Active drawer visibility', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.drawer.team_id', 'label' => 'Active drawer owner team', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.drawer.archived', 'label' => 'Active drawer archived', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.node.id', 'label' => 'Active node id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.node.type', 'label' => 'Active node type', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.node.title', 'label' => 'Active node title', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.node.restricted', 'label' => 'Active node restricted', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.node.archived', 'label' => 'Active node archived', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.node.inherit_access', 'label' => 'Active node access inheritance', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.node.access_count', 'label' => 'Active node ACL entry count', 'namespace' => 'resource', 'type' => 'integer', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.workspace.type', 'label' => 'Active Doc Drawer workspace type', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.workspace.id', 'label' => 'Active Doc Drawer workspace id', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:doc_drawer:attr.editor.mode', 'label' => 'Doc Drawer editor mode', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
        ];
        $relations = [
            ['id' => 'app:doc_drawer:rel.manager_teams', 'label' => 'Manager teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:doc_drawer:rel.member_teams', 'label' => 'Member teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:doc_drawer:rel.drawer_owner_teams', 'label' => 'Drawer owner teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'owner', 'traversal' => 'direct', 'resolver' => 'ownership', 'maxDepth' => 1],
            ['id' => 'app:doc_drawer:rel.drawer_shared_teams', 'label' => 'Drawer shared teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'consuming_team', 'traversal' => 'direct', 'resolver' => 'sharing', 'maxDepth' => 1],
        ];
        $contextProviders = [[
            'id' => 'app:doc_drawer:context.drawer', 'label' => 'Doc Drawer space/node/editor context', 'source' => 'app',
            'description' => 'Supplies active drawer/workspace/node/editor context, accessible drawers, drawer roles and team ownership relations.',
            'attributes' => array_column($attributes, 'id'),
            'relations' => array_column($relations, 'id'),
        ]];

        $drawerFields = $fields([
            'id', 'tenantId', 'key', 'name', 'description', 'visibility', 'teamId', 'teamName', 'createdBy', 'createdAt', 'updatedAt', 'archived',
            'storageStage', 'archiveEntryId', 'archiveYear', 'archivedAt', 'isOwner', 'isMember', 'counts' => $json, 'tree' => $json, 'nodes' => $json,
            'recentPages' => $json, 'permissions' => $json, 'accessMap' => $json, 'access' => $json, 'accessEvents' => $json,
            'warnings' => $json, 'adminCoverage' => $json, 'effectiveAccess' => $json, 'limits' => $json, 'drawers' => $json, 'total' => ['type' => 'integer'],
        ]);
        $nodeFields = $fields([
            'id', 'tenantId', 'drawerId', 'parentId', 'type', 'title', 'position' => ['type' => 'integer'], 'restricted', 'currentRevisionId',
            'currentFileId', 'createdBy', 'createdAt', 'updatedAt', 'archived', 'publishedRevisionId', 'inheritAccess', 'access' => $json,
            'accessMap' => $json, 'permissions' => $json, 'breadcrumbs' => $json, 'children' => $json, 'file' => $json, 'files' => $json,
            'revisions' => $json, 'revision' => $json, 'publishedRevision' => $json, 'canSave', 'workflow' => $json, 'limits' => $json,
            'events' => $json, 'inheritAccessChanged' => ['type' => 'boolean'], 'accessCount' => ['type' => 'integer'], 'effectiveAccess' => $json,
            'warnings' => $json, 'adminCoverage' => $json, 'affected' => ['type' => 'integer'],
        ]);
        $revisionFields = $fields([
            'id', 'tenantId', 'drawerId', 'nodeId', 'revisionNumber' => ['type' => 'integer'], 'parentRevisionId', 'title', 'message', 'markdown',
            'authorId', 'authorName', 'createdAt', 'hash', 'status', 'attachments' => $json, 'workflow' => $json, 'approval' => $json,
            'connectorSnapshots' => $json, 'revisions' => $json, 'currentRevisionId', 'permissions' => $json, 'drawer' => $json, 'node' => $json,
        ]);
        $commentFields = $fields([
            'id', 'tenantId', 'drawerId', 'nodeId', 'revisionId', 'parentId', 'body', 'anchor' => $json, 'resolved' => ['type' => 'boolean'],
            'resolvedBy', 'resolvedByName', 'resolvedAt', 'authorId', 'authorName', 'createdAt', 'updatedAt', 'events' => $json,
            'comments' => $json, 'total' => ['type' => 'integer'], 'permissions' => $json, 'accessMap' => $json, 'comment' => $json,
            'deleted' => ['type' => 'boolean'],
        ]);
        $manifestFields = $fields([
            'id', 'tenantId', 'drawerId', 'nodeId', 'revisionId', 'title', 'hash', 'status', 'pdf' => $json, 'signatures' => $json,
            'workflow' => $json, 'attachments' => $json, 'connectorSnapshots' => $json, 'createdAt', 'revokedAt', 'verify' => $json,
            'verification' => $json, 'evidence' => $json, 'manifests' => $json, 'total' => ['type' => 'integer'], 'permissions' => $json,
            'accessMap' => $json, 'manifest' => $json, 'signature' => $json, 'download' => ['type' => 'boolean'],
        ]);
        $fileFields = $fields([
            'id', 'tenantId', 'drawerId', 'nodeId', 'filename', 'mime', 'extension', 'sha256', 'sizeBytes' => ['type' => 'integer'],
            'uploadedById', 'uploadedByName', 'createdAt', 'file' => $json, 'markdownUrl', 'contentUrl', 'files' => $json,
            'fileId', 'svg', 'width' => ['type' => 'integer'], 'height' => ['type' => 'integer'], 'pageCount' => ['type' => 'integer'],
            'cellCount' => ['type' => 'integer'], 'warnings' => $json, 'diagrams' => $json, 'total' => ['type' => 'integer'], 'download' => ['type' => 'boolean'],
        ]);
        $templateFields = $fields([
            'id', 'label', 'titlePrefix', 'description', 'markdown', 'builtIn' => ['type' => 'boolean'], 'active' => ['type' => 'boolean'],
            'tenantId', 'createdBy', 'createdAt', 'updatedAt', 'template' => $json, 'templates' => $json, 'permissions' => $json,
            'deleted' => ['type' => 'boolean'],
        ]);
        $connectorFields = $fields([
            'id', 'tenantId', 'name', 'type', 'description', 'active' => ['type' => 'boolean'], 'baseUrl', 'operations' => $json,
            'headers' => $json, 'operationsConfig' => $json, 'connectors' => $json, 'total' => ['type' => 'integer'], 'permissions' => $json,
            'security' => $json, 'connector' => $json, 'deleted' => ['type' => 'boolean'], 'ok' => ['type' => 'boolean'], 'tests' => $json,
            'items' => $json, 'audit' => $json, 'includeInactive' => ['type' => 'boolean'], 'action', 'connectorId', 'limit' => ['type' => 'integer'], 'createdAt', 'updatedAt',
        ]);
        $downloadFields = $fields(['id', 'download', 'filename', 'mime']);

        $objects = [
            [
                'id' => $objectId('drawer'), 'label' => 'Drawer', 'icon' => 'bi-journals', 'scope' => 'tenant',
                'description' => 'A Doc Drawer documentation space with visibility, team ownership, ACLs and a node tree.',
                'fields' => $drawerFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('drawer'), 'list', 'GET', '/api/drawer/drawers', 'app:doc_drawer:drawer.view', 'drawer.list', ['query' => $query()]),
                    $method($objectId('drawer'), 'create', 'POST', '/api/drawer/drawers', 'app:doc_drawer:drawer.manage', 'drawer.create', ['action' => ['placement' => 'global', 'label' => 'New drawer']]),
                    $method($objectId('drawer'), 'read', 'GET', '/api/drawer/drawers/{id}', 'app:doc_drawer:drawer.view', 'drawer.read'),
                    $method($objectId('drawer'), 'update', 'PATCH', '/api/drawer/drawers/{id}', 'app:doc_drawer:drawer.manage', 'drawer.update'),
                    $method($objectId('drawer'), 'archive', 'POST', '/api/drawer/drawers/{id}/archive', 'app:doc_drawer:drawer.manage', 'drawer.archive'),
                    $method($objectId('drawer'), 'restore', 'POST', '/api/drawer/drawers/{id}/restore', 'app:doc_drawer:drawer.manage', 'drawer.restore'),
                    $method($objectId('drawer'), 'update_access', 'PATCH', '/api/drawer/drawers/{id}/access', 'app:doc_drawer:drawer.manage', 'drawer.update_access'),
                    $method($objectId('drawer'), 'create_node', 'POST', '/api/drawer/drawers/{id}/nodes', 'app:doc_drawer:drawer.edit', 'drawer.create_node'),
                    $method($objectId('drawer'), 'upload_file', 'POST', '/api/drawer/drawers/{id}/files', 'app:doc_drawer:drawer.edit', 'drawer.upload_file'),
                    $method($objectId('drawer'), 'upload_image', 'POST', '/api/drawer/drawers/{id}/images', 'app:doc_drawer:drawer.edit', 'drawer.upload_image'),
                    $method($objectId('drawer'), 'diagrams', 'GET', '/api/drawer/drawers/{id}/diagrams', 'app:doc_drawer:drawer.view', 'drawer.diagrams'),
                ],
            ],
            [
                'id' => $objectId('node'), 'label' => 'Document node', 'icon' => 'bi-file-earmark-richtext', 'scope' => 'tenant',
                'parent' => $objectId('drawer'), 'children' => [$objectId('revision'), $objectId('comment'), $objectId('manifest'), $objectId('file')],
                'description' => 'A folder, Markdown page or versioned file node inside a drawer tree.',
                'fields' => $nodeFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('node'), 'read', 'GET', '/api/drawer/nodes/{id}', 'app:doc_drawer:drawer.view', 'node.read'),
                    $method($objectId('node'), 'update', 'PATCH', '/api/drawer/nodes/{id}', 'app:doc_drawer:drawer.edit', 'node.update'),
                    $method($objectId('node'), 'access', 'GET', '/api/drawer/nodes/{id}/access', 'app:doc_drawer:drawer.view', 'node.access'),
                    $method($objectId('node'), 'update_access', 'PATCH', '/api/drawer/nodes/{id}/access', 'app:doc_drawer:drawer.manage', 'node.update_access'),
                    $method($objectId('node'), 'delete', 'DELETE', '/api/drawer/nodes/{id}', 'app:doc_drawer:drawer.edit', 'node.delete'),
                    $method($objectId('node'), 'archive', 'POST', '/api/drawer/nodes/{id}/archive', 'app:doc_drawer:drawer.edit', 'node.archive'),
                    $method($objectId('node'), 'restore', 'POST', '/api/drawer/nodes/{id}/restore', 'app:doc_drawer:drawer.edit', 'node.restore'),
                    $method($objectId('node'), 'save_revision', 'POST', '/api/drawer/nodes/{id}/revisions', 'app:doc_drawer:drawer.edit', 'node.save_revision'),
                    $method($objectId('node'), 'workflow', 'POST', '/api/drawer/nodes/{id}/workflow', 'app:doc_drawer:drawer.workflow', 'node.workflow'),
                    $method($objectId('node'), 'upload_version', 'POST', '/api/drawer/nodes/{id}/files', 'app:doc_drawer:drawer.edit', 'node.upload_version'),
                ],
            ],
            [
                'id' => $objectId('revision'), 'label' => 'Page revision', 'icon' => 'bi-clock-history', 'scope' => 'tenant',
                'parent' => $objectId('node'),
                'description' => 'An immutable Markdown revision with content hash, workflow events, attachments and connector snapshots.',
                'fields' => $revisionFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('revision'), 'list', 'GET', '/api/drawer/nodes/{id}/revisions', 'app:doc_drawer:drawer.view', 'revision.list', ['query' => $query()]),
                    $method($objectId('revision'), 'read', 'GET', '/api/drawer/nodes/{id}/revisions/{revId}', 'app:doc_drawer:drawer.view', 'revision.read'),
                ],
            ],
            [
                'id' => $objectId('comment'), 'label' => 'Page comment', 'icon' => 'bi-chat-dots', 'scope' => 'tenant',
                'parent' => $objectId('node'),
                'description' => 'Threaded page review comment with optional inline quote/revision anchor and resolve history.',
                'fields' => $commentFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('comment'), 'list', 'GET', '/api/drawer/nodes/{id}/comments', 'app:doc_drawer:drawer.view', 'comment.list', ['query' => $query()]),
                    $method($objectId('comment'), 'create', 'POST', '/api/drawer/nodes/{id}/comments', 'app:doc_drawer:drawer.comment', 'comment.create'),
                    $method($objectId('comment'), 'resolve', 'POST', '/api/drawer/comments/{id}/resolve', 'app:doc_drawer:drawer.comment', 'comment.resolve'),
                    $method($objectId('comment'), 'reopen', 'POST', '/api/drawer/comments/{id}/reopen', 'app:doc_drawer:drawer.comment', 'comment.reopen'),
                    $method($objectId('comment'), 'delete', 'DELETE', '/api/drawer/comments/{id}', 'app:doc_drawer:drawer.comment', 'comment.delete'),
                ],
            ],
            [
                'id' => $objectId('manifest'), 'label' => 'Snapshot manifest', 'icon' => 'bi-file-earmark-check', 'scope' => 'tenant',
                'parent' => $objectId('node'),
                'description' => 'Immutable signed snapshot manifest binding an approved/published revision and optional PDF hash.',
                'fields' => $manifestFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('manifest'), 'list', 'GET', '/api/drawer/nodes/{id}/manifests', 'app:doc_drawer:drawer.view', 'manifest.list', ['query' => $query()]),
                    $method($objectId('manifest'), 'create', 'POST', '/api/drawer/nodes/{id}/manifests', 'app:doc_drawer:drawer.manifest', 'manifest.create'),
                    $method($objectId('manifest'), 'read', 'GET', '/api/drawer/manifests/{id}', 'app:doc_drawer:drawer.view', 'manifest.read'),
                    $method($objectId('manifest'), 'attach_pdf', 'POST', '/api/drawer/manifests/{id}/pdf', 'app:doc_drawer:drawer.manifest', 'manifest.attach_pdf'),
                    $method($objectId('manifest'), 'pdf', 'GET', '/api/drawer/manifests/{id}/pdf', 'app:doc_drawer:drawer.view', 'download.manifest_pdf', [
                        'query' => $query(['download' => ['field' => 'download', 'operators' => ['eq']]], [], [], null, 'desc', 100, ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'drawer']),
                    ]),
                    $method($objectId('manifest'), 'bundle', 'GET', '/api/drawer/manifests/{id}/bundle', 'app:doc_drawer:drawer.view', 'download.manifest_bundle'),
                    $method($objectId('manifest'), 'add_signature', 'POST', '/api/drawer/manifests/{id}/signatures', 'app:doc_drawer:drawer.manifest', 'manifest.add_signature'),
                    $method($objectId('manifest'), 'revoke_signature', 'POST', '/api/drawer/manifests/{id}/signatures/{sigId}/revoke', 'app:doc_drawer:drawer.manifest', 'manifest.revoke_signature'),
                    $method($objectId('manifest'), 'revoke', 'POST', '/api/drawer/manifests/{id}/revoke', 'app:doc_drawer:drawer.manifest', 'manifest.revoke'),
                    $method($objectId('manifest'), 'verify', 'GET', '/api/drawer/manifests/{id}/verify', 'app:doc_drawer:drawer.view', 'manifest.verify'),
                ],
            ],
            [
                'id' => $objectId('file'), 'label' => 'Drawer file', 'icon' => 'bi-file-earmark-arrow-down', 'scope' => 'tenant',
                'parent' => $objectId('node'),
                'description' => 'A versioned content-addressed drawer file or image with integrity-checked download and diagram rendering.',
                'fields' => $fileFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('file'), 'content', 'GET', '/api/drawer/files/{id}/content', 'app:doc_drawer:drawer.view', 'download.content', [
                        'query' => $query(['download' => ['field' => 'download', 'operators' => ['eq']]], [], [], null, 'desc', 100, ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'drawer']),
                    ]),
                    $method($objectId('file'), 'diagram', 'GET', '/api/drawer/files/{id}/diagram', 'app:doc_drawer:drawer.view', 'file.diagram'),
                ],
            ],
            [
                'id' => $objectId('template'), 'label' => 'Drawer template', 'icon' => 'bi-file-earmark-plus', 'scope' => 'tenant',
                'description' => 'Built-in and tenant Markdown page template scaffold.',
                'fields' => $templateFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('template'), 'list', 'GET', '/api/drawer/templates', 'app:doc_drawer:drawer.view', 'template.list', ['query' => $query()]),
                    $method($objectId('template'), 'create', 'POST', '/api/drawer/templates', 'app:doc_drawer:drawer.manage', 'template.create'),
                    $method($objectId('template'), 'update', 'PATCH', '/api/drawer/templates/{id}', 'app:doc_drawer:drawer.manage', 'template.update'),
                    $method($objectId('template'), 'delete', 'DELETE', '/api/drawer/templates/{id}', 'app:doc_drawer:drawer.manage', 'template.delete'),
                ],
            ],
            [
                'id' => $objectId('connector'), 'label' => 'Drawer connector', 'icon' => 'bi-plug', 'scope' => 'tenant',
                'description' => 'Admin-managed external connector definition and page-ACL-checked snapshot/live proxy invocation.',
                'fields' => $connectorFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('connector'), 'list', 'GET', '/api/drawer/connectors', 'app:doc_drawer:drawer.manage', 'connector.list', [
                        'query' => $query(['includeInactive' => ['field' => 'includeInactive', 'operators' => ['eq']]], ['name', 'type'], ['name'], 'name', 'asc', 100),
                    ]),
                    $method($objectId('connector'), 'options', 'GET', '/api/drawer/connectors/options', 'app:doc_drawer:drawer.view', 'connector.options'),
                    $method($objectId('connector'), 'audit', 'GET', '/api/drawer/connectors/audit', 'app:doc_drawer:drawer.manage', 'connector.audit', [
                        'query' => $query([
                            'connectorId' => ['field' => 'connectorId', 'operators' => ['eq', 'in']],
                            'action' => ['field' => 'action', 'operators' => ['eq', 'in']],
                            'limit' => ['field' => 'limit', 'operators' => ['eq']],
                        ], [], ['createdAt'], 'createdAt', 'desc', 100),
                    ]),
                    $method($objectId('connector'), 'create', 'POST', '/api/drawer/connectors', 'app:doc_drawer:drawer.manage', 'connector.create'),
                    $method($objectId('connector'), 'read', 'GET', '/api/drawer/connectors/{id}', 'app:doc_drawer:drawer.manage', 'connector.read'),
                    $method($objectId('connector'), 'update', 'PATCH', '/api/drawer/connectors/{id}', 'app:doc_drawer:drawer.manage', 'connector.update'),
                    $method($objectId('connector'), 'delete', 'DELETE', '/api/drawer/connectors/{id}', 'app:doc_drawer:drawer.manage', 'connector.delete'),
                    $method($objectId('connector'), 'test', 'POST', '/api/drawer/connectors/{id}/test', 'app:doc_drawer:drawer.manage', 'connector.test'),
                    $method($objectId('connector'), 'invoke', 'POST', '/api/drawer/nodes/{id}/connectors/{connectorId}/invoke', 'app:doc_drawer:drawer.view', 'connector.invoke'),
                ],
            ],
        ];

        $screen = static function (string $id, string $object, string $kind, string $title, string $subtitle, array $metadata, array $extra = []): array {
            return array_merge(['id' => 'app:doc_drawer:screen.' . $id, 'object' => $object, 'kind' => $kind, 'title' => $title, 'subtitle' => $subtitle, 'metadata' => $metadata], $extra);
        };
        $nav = static fn (string $group, string $key, string $label, string $icon, int $order): array => [
            'group' => $group, 'key' => $key, 'label' => $label, 'icon' => $icon, 'order' => $order,
        ];
        $slot = static fn (string $id, string $component, string $label): array => [
            'id' => $id, 'region' => 'main', 'component' => $component, 'kind' => 'custom', 'label' => $label, 'metadata' => [],
        ];
        $screens = [
            $screen('library', $objectId('drawer'), 'custom', 'Drawer library', 'Accessible documentation spaces and archived drawers', [
                'route' => '/drawer', 'operation' => 'list',
                'nav' => $nav('workspace', 'drawers', 'Library', 'bi-journals', 10),
            ], ['slots' => [$slot('drawer_library_page', 'drawer-home', 'Drawer library')]]),
            $screen('space', $objectId('drawer'), 'custom', 'Drawer space', 'Folder, page and file tree with document actions', [
                'route' => '/drawer/drawers/:id', 'operation' => 'read',
            ], ['slots' => [$slot('drawer_space_page', 'drawer-space', 'Drawer space')]]),
            $screen('page', $objectId('node'), 'custom', 'Document', 'Published or draft Markdown page with comments and signed snapshots', [
                'route' => '/drawer/pages/:id', 'operation' => 'read',
            ], ['slots' => [$slot('drawer_page_page', 'drawer-page', 'Document page')]]),
            $screen('editor', $objectId('node'), 'custom', 'Edit document', 'WYSIWYG Markdown editor with image upload and embed insertion', [
                'route' => '/drawer/pages/:id/edit', 'operation' => 'read',
            ], ['slots' => [$slot('drawer_editor_page', 'drawer-editor', 'Document editor')]]),
            $screen('history', $objectId('node'), 'custom', 'Revision history', 'Revision list and line diff comparison', [
                'route' => '/drawer/pages/:id/history', 'operation' => 'list',
            ], ['slots' => [$slot('drawer_history_page', 'drawer-history', 'Revision history')]]),
            $screen('file', $objectId('node'), 'custom', 'File', 'File metadata, preview, download and immutable versions', [
                'route' => '/drawer/files/:id', 'operation' => 'read',
            ], ['slots' => [$slot('drawer_file_page', 'drawer-file', 'Drawer file')]]),
        ];

        return [
            'appId' => 'doc_drawer',
            'schemaVersion' => 1,
            'modelVersion' => '2026.12',
            'objects' => $objects,
            'capabilities' => $capabilities,
            'rolePacks' => $rolePacks,
            'roleSlots' => [],
            'attributes' => $attributes,
            'relations' => $relations,
            'contextProviders' => $contextProviders,
            'screens' => $screens,
            'routes' => [],
            'metadata' => [
                'apiPrefix' => '/api/drawer',
                'landing' => 'app:doc_drawer:screen.library',
                'workspaceType' => 'drawer',
                'treeRootResolver' => 'app:doc_drawer:drawer',
                'navigationGroups' => [
                    ['id' => 'workspace', 'label' => 'Documentation', 'icon' => 'bi-journals', 'order' => 10],
                    ['id' => 'administration', 'label' => 'Administration', 'icon' => 'bi-gear', 'order' => 20],
                ],
            ],
        ];
    }
}
