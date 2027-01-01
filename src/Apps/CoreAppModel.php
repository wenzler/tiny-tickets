<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Core platform identity, administration, integration and public/auth AppModel
 * declaration (#150). Tenant-user administration objects use scoped capability
 * methods; public, auth, setup and delegated-provider endpoints are explicitly
 * classified routes without tenant-user RBAC.
 */
final class CoreAppModel
{
    /** @param callable(string,string,string): mixed $handler @param callable(string): mixed $routeHandler @return array<string,mixed> */
    public static function definition(callable $handler, callable $routeHandler): array
    {
        $scopes = ['platform', 'all_tenants', 'global', 'tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'project', 'drawer', 'queue', 'ci', 'service', 'resource'];
        $actors = ['user', 'service_account', 'delegated_app', 'actorless_provider'];
        $json = ['type' => 'json'];

        $field = static function (string $name, string $type = 'string', array $meta = []): array {
            if (!isset($meta['label'])) {
                $meta['label'] = ucfirst(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name) ?? $name)));
            }
            return ['name' => $name, 'type' => $type, 'metadata' => $meta];
        };
        $fields = static function (array $list) use ($field, $json): array {
            $out = [];
            foreach ($list as $key => $value) {
                if (is_array($value)) {
                    $name = is_string($key) ? $key : (string) ($value['name'] ?? '');
                    unset($value['name']);
                    $out[] = $field($name, (string) ($value['type'] ?? 'string'), is_array($value['metadata'] ?? null) ? $value['metadata'] : array_diff_key($value, ['type' => true]));
                } else {
                    $name = (string) $value;
                    $type = 'string';
                    if (substr($name, -2) === 'At' || $name === 'timestamp') {
                        $type = 'datetime';
                    } elseif (in_array($name, ['active', 'enabled', 'readOnly', 'actorless', 'isDefault', 'isMaster', 'isPlatformAdmin', 'canManage', 'canView', 'pending', 'current', 'delivered', 'archived', 'system', 'canAccessSetup'], true)) {
                        $type = 'boolean';
                    } elseif (in_array($name, ['limit', 'offset', 'total', 'version', 'attempts', 'sizeBytes', 'memberCount', 'count', 'order', 'sortOrder', 'rotateDays'], true)) {
                        $type = 'integer';
                    }
                    $out[] = $field($name, $type);
                }
            }
            return $out;
        };

        $method = static function (string $objectId, string $operation, string $httpMethod, string $path, string $capability, string $kind, array $extra = []) use ($handler, $scopes): array {
            $upper = strtoupper($httpMethod);
            $mutating = array_key_exists('mutating', $extra)
                ? (bool) $extra['mutating']
                : in_array($upper, ['POST', 'PATCH', 'PUT', 'DELETE'], true);
            $base = [
                'operation' => $operation,
                'httpMethod' => $upper,
                'path' => $path,
                'handler' => $handler($objectId, $operation, $kind),
                'capability' => $capability,
                'scopeKinds' => $extra['scopeKinds'] ?? $scopes,
                'metadata' => ['target' => 'provider', 'mutating' => $mutating],
            ];
            if (isset($extra['query'])) {
                $base['query'] = $extra['query'];
            }
            return $base;
        };
        $objectId = static fn (string $name): string => 'app:core:' . $name;

        $capabilityDefs = [
            ['id' => 'app:core:access', 'alias' => 'core:session.access', 'label' => 'Core authenticated access', 'description' => 'Baseline authenticated core route/screen access; service policy enforces operation-specific rules.'],
            ['id' => 'app:core:admin.users', 'alias' => 'core:admin.users', 'label' => 'Manage users', 'description' => 'Read/manage tenant users, roles, invitations and account administration.'],
            ['id' => 'app:core:admin.groups', 'alias' => 'core:admin.groups', 'label' => 'Manage teams/groups', 'description' => 'Manage shared teams, groups and hierarchy.'],
            ['id' => 'app:core:admin.auth', 'alias' => 'core:admin.auth', 'label' => 'Manage authentication', 'description' => 'Configure authentication security, directories, OIDC and role mapping.'],
            ['id' => 'app:core:admin.i18n', 'alias' => 'core:admin.i18n', 'label' => 'Manage translations', 'description' => 'Edit installation translation catalogs.'],
            ['id' => 'app:core:admin.integrations', 'alias' => 'core:admin.integrations', 'label' => 'Manage integrations', 'description' => 'Manage webhook subscriptions, deliveries and event replay.'],
            ['id' => 'app:core:admin.mail', 'alias' => 'core:admin.mail', 'label' => 'Manage mail accounts', 'description' => 'Manage mail accounts, delivery agents and agent setup blueprints.'],
            ['id' => 'app:core:admin.notifications', 'alias' => 'core:admin.notifications', 'label' => 'Manage email outbox', 'description' => 'Review and retry transactional email outbox messages.'],
            ['id' => 'app:core:admin.platform', 'alias' => 'core:admin.platform', 'label' => 'Manage platform control plane', 'description' => 'Provision/restore tenants and inspect control-plane health.'],
            ['id' => 'app:core:admin.storage', 'alias' => 'core:admin.storage', 'label' => 'Manage tenant storage', 'description' => 'Configure, test and back up tenant storage profiles.'],
            ['id' => 'app:core:admin.tenant', 'alias' => 'core:admin.tenant', 'label' => 'Manage tenant settings', 'description' => 'Manage tenant administration, quotas, app grants/credentials and workspace plugins.'],
            ['id' => 'app:core:admin.tenants', 'alias' => 'core:admin.tenants', 'label' => 'Manage tenants', 'description' => 'Create, clone, import, export and delete tenant workspaces.'],
            ['id' => 'app:core:data.manage', 'alias' => 'core:data.manage', 'label' => 'Manage data administration', 'description' => 'View and submit data administration resources, categories and option lists.'],
            ['id' => 'app:core:data.approve', 'alias' => 'core:data.approve', 'label' => 'Approve data administration', 'description' => 'Approve or reject maker-checker data changes.'],
            ['id' => 'app:core:delegated.audit', 'alias' => 'core:delegated.audit', 'label' => 'Delegated audit area', 'description' => 'Scoped delegated audit administration.'],
            ['id' => 'app:core:delegated.groups', 'alias' => 'core:delegated.groups', 'label' => 'Delegated groups area', 'description' => 'Scoped delegated team/group administration.'],
            ['id' => 'app:core:delegated.mail', 'alias' => 'core:delegated.mail', 'label' => 'Delegated mail area', 'description' => 'Scoped delegated mail/notification administration.'],
            ['id' => 'app:core:delegated.users', 'alias' => 'core:delegated.users', 'label' => 'Delegated users area', 'description' => 'Scoped delegated user administration.'],
            ['id' => 'app:core:events.read', 'alias' => 'core:events.read', 'label' => 'Read domain events', 'description' => 'Read the tenant domain event stream.'],
            ['id' => 'app:core:federation.manage', 'alias' => 'core:federation.manage', 'label' => 'Manage federation', 'description' => 'Manage connected installation peers and cross-install references.'],
            ['id' => 'app:core:mail.agent', 'alias' => 'core:mail.agent', 'label' => 'Operate mail agent', 'description' => 'Queue, lease, acknowledge, bounce and heartbeat mail agent deliveries.'],
            ['id' => 'app:core:scim.provision', 'alias' => 'core:scim.provision', 'label' => 'SCIM provisioning', 'description' => 'Provision SCIM 2.0 users and groups.'],
            ['id' => 'app:core:user.lookup', 'alias' => 'core:user.lookup', 'label' => 'Lookup contacts', 'description' => 'Search tenant users/customer contacts and open contact cards.'],
            ['id' => 'app:core:user.tokens', 'alias' => 'core:user.tokens', 'label' => 'Manage personal API tokens', 'description' => 'List, create and revoke user API tokens subject to service ownership policy.'],
            ['id' => 'app:core:groups.read', 'alias' => 'core:groups.read', 'label' => 'Read teams/groups', 'description' => 'List shared teams/groups for forms and assignment pickers.'],
            ['id' => 'app:core:admin.setup', 'alias' => 'core:admin.setup', 'label' => 'Open administration', 'description' => 'Open the administration overview and setup screens.'],
            ['id' => 'app:core:notification_settings', 'alias' => 'core:notification_settings.manage', 'label' => 'Manage notification bindings', 'description' => 'Manage default/per-queue mail account bindings.'],
            ['id' => 'app:core:tenants.access', 'alias' => 'core:tenants.access', 'label' => 'View tenant workspaces', 'description' => 'Read tenant list/settings, quotas and exports within service policy.'],
            ['id' => 'app:core:access_grants.manage', 'alias' => 'core:access_grants.manage', 'label' => 'Manage access grants', 'description' => 'Manage generic object access grants.'],
            ['id' => 'app:core:webhook.events.read', 'alias' => 'core:webhook.events.read', 'label' => 'Read webhook events', 'description' => 'Read domain/webhook event stream with integration policy.'],
        ];
        $capabilities = [];
        foreach ($capabilityDefs as $cap) {
            $capabilities[] = [
                'id' => $cap['id'],
                'label' => $cap['label'],
                'description' => $cap['description'],
                'scopeKinds' => $scopes,
                'actorKinds' => $actors,
                'aliases' => [$cap['alias']],
            ];
        }

        $memberCaps = [
            'app:core:access',
            'app:core:groups.read',
            'app:core:user.lookup',
            'app:core:user.tokens',
            'app:core:scim.provision',
        ];
        $adminAll = [
            'app:core:access', 'app:core:groups.read', 'app:core:user.lookup', 'app:core:user.tokens', 'app:core:admin.users', 'app:core:admin.groups', 'app:core:admin.auth',
            'app:core:admin.i18n', 'app:core:admin.integrations', 'app:core:admin.mail',
            'app:core:admin.notifications', 'app:core:admin.platform', 'app:core:admin.storage',
            'app:core:admin.tenant', 'app:core:admin.tenants', 'app:core:data.manage', 'app:core:data.approve',
            'app:core:delegated.audit', 'app:core:delegated.groups', 'app:core:delegated.mail',
            'app:core:delegated.users', 'app:core:events.read', 'app:core:federation.manage',
            'app:core:mail.agent', 'app:core:scim.provision', 'app:core:admin.setup',
            'app:core:notification_settings', 'app:core:tenants.access', 'app:core:access_grants.manage',
            'app:core:webhook.events.read',
        ];
        $role = static function (string $key, string $label, string $description, array $caps, array $extraMeta = []) use ($scopes, $actors): array {
            return [
                'id' => 'app:core:' . $key,
                'label' => $label,
                'description' => $description,
                'capabilities' => array_values(array_unique($caps)),
                'allowedScopes' => $scopes,
                'allowedActorKinds' => $actors,
                'metadata' => array_merge(['rank' => 20, 'color' => 'secondary'], $extraMeta),
            ];
        };
        $roleDefs = [
            'app:core:member' => $role('member', 'Core member', 'Baseline authenticated core access for all tenant principals; services enforce domain permissions.', $memberCaps, ['rank' => 10]),
            'app:core:super_admin' => $role('super_admin', 'Core master administrator', 'Derived master administrator binding for all core AppModel capabilities; not directly assignable.', $adminAll, ['rank' => 60, 'color' => 'danger', 'assignable' => false]),
            'app:core:platform_admin' => $role('platform_admin', 'Core platform administrator', 'Platform administrator mapping for control-plane and administration routes; service rules enforce tenant boundaries.', array_merge($memberCaps, [
                'app:core:admin.platform', 'app:core:admin.storage', 'app:core:admin.tenants', 'app:core:admin.tenant',
                'app:core:admin.auth', 'app:core:admin.setup', 'app:core:tenants.access', 'app:core:delegated.audit',
            ]), ['rank' => 65, 'color' => 'danger']),
            'app:core:tenant_admin' => $role('tenant_admin', 'Core tenant administrator', 'Tenant administrator mapping for core administration routes within service-enforced scope.', array_merge($memberCaps, [
                'app:core:admin.users', 'app:core:admin.groups', 'app:core:admin.auth', 'app:core:admin.integrations',
                'app:core:admin.mail', 'app:core:admin.notifications', 'app:core:admin.storage', 'app:core:admin.tenant',
                'app:core:admin.setup', 'app:core:data.manage', 'app:core:federation.manage',
                'app:core:notification_settings', 'app:core:tenants.access', 'app:core:access_grants.manage',
                'app:core:events.read', 'app:core:webhook.events.read',
            ]), ['rank' => 50, 'color' => 'primary']),
            'app:core:delegated_admin' => $role('delegated_admin', 'Core delegated administrator', 'Scoped delegated administration mapping; AuthorizationService admin-area scopes enforce each delegated area.', array_merge($memberCaps, [
                'app:core:admin.users', 'app:core:admin.groups', 'app:core:admin.mail', 'app:core:notification_settings',
                'app:core:delegated.users', 'app:core:delegated.groups', 'app:core:delegated.mail', 'app:core:delegated.audit',
                'app:core:admin.setup',
            ]), ['rank' => 45, 'color' => 'info']),
            'app:core:data_admin' => $role('data_admin', 'Core data administrator', 'Mapping for data administrators managing categories/lists/resources with maker-checker submission.', array_merge($memberCaps, [
                'app:core:data.manage', 'app:core:admin.groups',
            ]), ['rank' => 30, 'color' => 'info']),
            'app:core:data_manager' => $role('data_manager', 'Core data manager', 'Mapping for data managers approving maker-checker changes and managing data administration.', array_merge($memberCaps, [
                'app:core:data.manage', 'app:core:data.approve', 'app:core:admin.groups',
            ]), ['rank' => 35, 'color' => 'success']),
            'app:core:message_gateway' => $role('message_gateway', 'Core messaging gateway', 'Message gateway mail-agent token role.', array_merge($memberCaps, ['app:core:mail.agent']), ['rank' => 25, 'color' => 'secondary']),
            'app:core:integration_client' => $role('integration_client', 'Core integration client', 'Integration API token role for event reads.', array_merge($memberCaps, ['app:core:events.read', 'app:core:webhook.events.read']), ['rank' => 25, 'color' => 'secondary']),
            'app:core:scim_provisioner' => $role('scim_provisioner', 'Core SCIM provisioner', 'SCIM 2.0 provisioning token role.', array_merge($memberCaps, ['app:core:scim.provision']), ['rank' => 25, 'color' => 'secondary']),
        ];
        $rolePacks = [[
            'id' => 'app:core:role_pack.core',
            'label' => 'Core platform roles',
            'version' => '2027.01',
            'description' => 'Core identity, administration, data, integration and provider capability roles mapped from legacy core configuration roles.',
            'metadata' => [
                'capabilityRoleMappings' => [
                    'core:master_administrator' => ['roleId' => 'app:core:super_admin', 'scopeType' => 'platform'],
                    'core:platform_administrator' => ['roleId' => 'app:core:platform_admin', 'scopeType' => 'platform'],
                    'core:tenant_administrator' => ['roleId' => 'app:core:tenant_admin', 'scopeType' => 'tenant'],
                    'core:delegated_admin' => ['roleId' => 'app:core:delegated_admin', 'scopeType' => 'tenant'],
                    'core:message_gateway' => ['roleId' => 'app:core:message_gateway', 'scopeType' => 'tenant'],
                    'core:integration_client' => ['roleId' => 'app:core:integration_client', 'scopeType' => 'tenant'],
                    'core:scim_provisioner' => ['roleId' => 'app:core:scim_provisioner', 'scopeType' => 'tenant'],
                    'app:tiny_tickets:data_manager' => ['roleId' => 'app:core:data_manager', 'scopeType' => 'tenant'],
                    'app:tiny_tickets:data_admin' => ['roleId' => 'app:core:data_admin', 'scopeType' => 'tenant'],
                ],
                'defaultRoleMapping' => ['roleId' => 'app:core:member', 'scopeType' => 'tenant'],
            ],
            'roles' => $roleDefs,
        ]];

        $relationDefs = [
            ['id' => 'core.rel.member_teams', 'label' => 'Core member teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'core.rel.manager_teams', 'label' => 'Core manager teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
        ];
        $attributeDefs = [
            ['id' => 'core.attr.actor.team_ids', 'label' => 'Core actor teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'core.attr.actor.member_teams', 'label' => 'Core member teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'core.attr.actor.manager_teams', 'label' => 'Core managed teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'core.attr.actor.platform_admin', 'label' => 'Platform administrator actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'core.attr.actor.master_admin', 'label' => 'Master administrator actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'core.attr.actor.tenant_admin', 'label' => 'Tenant administrator actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'core.attr.actor.token_auth', 'label' => 'Token authenticated actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'core.attr.actor.is_actorless', 'label' => 'Actorless provider principal', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'core.attr.actor.subject', 'label' => 'On-behalf-of subject', 'namespace' => 'subject', 'type' => 'string', 'source' => 'context'],
            ['id' => 'core.attr.actor.delegated_app', 'label' => 'Delegated app caller', 'namespace' => 'subject', 'type' => 'string', 'source' => 'context'],
            ['id' => 'core.attr.environment.is_read_only', 'label' => 'Read-only deployment', 'namespace' => 'environment', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'core.attr.environment.tenant_slug', 'label' => 'Active tenant slug', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'core.attr.admin.workspace_type', 'label' => 'Active core workspace type', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'core.attr.admin.workspace_id', 'label' => 'Active core workspace id', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
        ];
        $contextProviderDefs = [[
            'id' => 'core:context.platform', 'label' => 'Core identity/admin/platform/integration context', 'source' => 'app',
            'description' => 'Supplies platform/master/tenant admin, token/grant/on-behalf-of, delegated-app/actorless, read-only/environment, workspace and team context.',
            'attributes' => array_column($attributeDefs, 'id'),
            'relations' => array_column($relationDefs, 'id'),
        ]];

        $query = static function (array $filters = [], int $maxLimit = 5000): array {
            $clean = [];
            foreach ($filters as $name) {
                $clean[$name] = ['field' => $name, 'operators' => ['eq', 'in', 'like', 'contains']];
            }
            return [
                'filters' => $clean,
                'search' => ['search', 'query'],
                'sorts' => ['createdAt', 'updatedAt', 'name', 'email', 'lastSeenAt', 'status', 'id'],
                'defaultSort' => 'createdAt',
                'defaultOrder' => 'desc',
                'defaultLimit' => 100,
                'maxLimit' => $maxLimit,
                'scopeKinds' => ['tenant', 'platform', 'global', 'all_tenants'],
            ];
        };
        $commonQueryFields = ['search', 'sort', 'order', 'limit', 'offset', 'status', 'active', 'role', 'type', 'kind', 'group', 'queue', 'listKey', 'objectType', 'objectId', 'app', 'appId', 'includeShared', 'token', 'direction', 'installId', 'providerApp', 'ownerType', 'ownerId', 'format', 'profile', 'event', 'outcome', 'userId', 'tenant', 'tenantSlug', 'mode', 'attachments', 'since', 'before', 'events', 'subject', 'destination', 'delivered', 'failed', 'pending', 'page', 'pageSize', 'table', 'tab'];

        $objects = [];
        $addObject = static function (string $id, string $label, string $icon, string $description, array $fieldNames, array $methods) use (&$objects, $fields, $json): void {
            $objects[] = [
                'id' => $id,
                'label' => $label,
                'icon' => $icon,
                'scope' => 'tenant',
                'description' => $description,
                'fields' => $fields(array_merge($fieldNames, ['id', 'tenantId', 'version' => ['type' => 'integer'], 'createdAt', 'updatedAt', 'search', 'sort', 'order', 'limit', 'offset', 'total' => ['type' => 'integer'], 'items' => $json, 'rows' => $json, 'data' => $json, 'permissions' => $json, 'access' => $json, 'meta' => $json])),
                'metadata' => ['target' => 'provider'],
                'methods' => $methods,
            ];
        };

        $userFields = ['name', 'email', 'title', 'phone', 'location', 'role', 'roles', 'groups', 'groupIds', 'groupNames', 'assignments', 'active', 'authSource', 'accountType', 'apiOnly', 'isMaster', 'isTenantAdmin', 'directoryGroups', 'lastLoginAt', 'token', 'apiToken', 'tokens', 'contactId', 'organisationName'];
        $tenantFields = ['name', 'slug', 'brandColor', 'logoUrl', 'supportEmail', 'timezone', 'loginMessage', 'domains', 'storage', 'strictFourEyes', 'demo', 'backup', 'package', 'bundle', 'dryRun', 'includeUsers', 'includeTransactions', 'summary', 'deleted', 'confirmSlug'];
        $adminFields = ['name', 'code', 'description', 'kind', 'parentId', 'managerIds', 'deputyIds', 'memberIds', 'members', 'memberCount', 'memberNames', 'memberSummary', 'children', 'labels', 'pending', 'change', 'result', 'message'];
        $authFields = ['locale', 'translations', 'catalogs', 'locales', 'keys', 'form', 'handler', 'availableHandlers', 'directory', 'mainApp', 'apps', 'enabledApps', 'sharedAdmin', 'adminSections', 'app', 'plugin', 'enabled', 'version', 'source', 'abilities', 'tokenType', 'challengeId', 'code', 'secret', 'otpauthUrl', 'recoveryCodes', 'recoveryCodesRemaining', 'required', 'enabledAt', 'sessions', 'events', 'revoked', 'current', 'provider', 'userAgent', 'ip', 'at', 'event', 'outcome', 'userId', 'actorType', 'contextFingerprint', 'effectiveAccess'];
        $mailFields = ['name', 'email', 'enabled', 'isDefault', 'provider', 'profile', 'outboundEnabled', 'inboundEnabled', 'host', 'port', 'username', 'password', 'encryption', 'fromName', 'fromEmail', 'replyTo', 'maxPerHour', 'batchSize', 'status', 'lastSeenAt', 'lastError', 'versionText', 'accounts', 'agentName', 'queueId', 'queueEmail', 'toEmail', 'toName', 'subject', 'kind', 'attempts', 'leaseToken', 'leaseExpiresAt', 'sentAt', 'transport', 'recipient', 'error', 'canRetry', 'sentLabel', 'ticketId', 'ticketNumber', 'replyToEmail', 'references', 'inReplyTo', 'from', 'accountEmail', 'diagnostic', 'matched', 'defaultMailAccountId', 'groupAccounts', 'mailAccounts', 'groups', 'settings', 'queues', 'agents', 'blueprint', 'profiles'];
        $dataFields = ['key', 'label', 'value', 'icon', 'color', 'sortOrder', 'listKey', 'listKeys', 'entries', 'objectTypes', 'categories', 'base', 'resource', 'resources', 'optionLists', 'catalog', 'changes', 'entries', 'method', 'path', 'query', 'body', 'summary', 'status', 'submittedById', 'submittedByName', 'submittedByEmail', 'submittedAt', 'decidedById', 'decidedByName', 'decidedAt', 'decisionNote', 'result', 'approval', 'note', 'decision'];
        $platformFields = ['install', 'apiVersion', 'supportedVersions', 'mediaType', 'apiVersionHeader', 'authModes', 'legacyPaths', 'deprecationPolicy', 'peers', 'peer', 'active', 'direction', 'credentials', 'credential', 'clientId', 'clientSecret', 'secret', 'grants', 'scopes', 'provider', 'appId', 'grant', 'credentialId', 'endpointId', 'label', 'url', 'method', 'headers', 'tokenUrl', 'authType', 'timeoutSeconds', 'lastStatus', 'lastCheckedAt', 'ownerType', 'ownerId', 'installId', 'objectType', 'objectId', 'remote', 'reference', 'refresh', 'links', 'linked', 'system', 'providerEndpoints', 'serviceAccounts', 'federationIdentity', 'federationPeers', 'federation'];
        $webhookFields = ['events', 'deliveries', 'subscriptions', 'subscription', 'event', 'url', 'secret', 'eventTypes', 'active', 'enabled', 'status', 'attempts', 'responseStatus', 'error', 'lastAttemptAt', 'nextAttemptAt', 'deliveredAt', 'payload', 'subscriptionId', 'eventId', 'replayed'];
        $scimFields = ['schemas', 'userName', 'displayName', 'active', 'emails', 'name', 'givenName', 'familyName', 'externalId', 'members', 'groups', 'Resources', 'totalResults', 'startIndex', 'itemsPerPage', 'filter', 'attributes', 'excludedAttributes'];
        $identityFields = ['providers', 'assertion', 'providerId', 'tenant', 'tenantSlug', 'redirectUrl', 'state', 'code', 'token', 'accessToken', 'refreshToken', 'expiresAt', 'appId', 'deployment', 'health', 'bootstrap', 'audience', 'issuer', 'clientId', 'redirectUris', 'allowedOrigins'];
        $accessFields = ['appId', 'objectType', 'objectId', 'principalType', 'principalId', 'role', 'permission', 'grant', 'grants', 'metadata', 'deleted'];

        $objects = [];
        // Health/setup/auth explicit-route carrier object (no object methods needed for public routes).
        $objects[] = [
            'id' => $objectId('health'), 'label' => 'Core health', 'icon' => 'bi-heart-pulse', 'scope' => 'tenant',
            'description' => 'Explicit public/auth/provider core routes and platform health endpoints.',
            'fields' => $fields(['id', 'tenantId', 'status', 'app', 'version', 'time', 'storage', 'ha', 'live', 'ready']),
            'metadata' => ['target' => 'provider'], 'methods' => [],
        ];

        $userMethods = [
            $method($objectId('user'), 'browse', 'GET', '/api/users', 'app:core:admin.users', 'user.browse'),
            $method($objectId('user'), 'lookup', 'GET', '/api/users/lookup', 'app:core:user.lookup', 'user.lookup'),
            $method($objectId('user'), 'contact', 'GET', '/api/users/{id}/contact', 'app:core:user.lookup', 'user.contact'),
            $method($objectId('user'), 'create', 'POST', '/api/users', 'app:core:admin.users', 'user.create'),
            $method($objectId('user'), 'invite', 'POST', '/api/users/{id}/invite', 'app:core:admin.users', 'user.invite'),
            $method($objectId('user'), 'update', 'PATCH', '/api/users/{id}', 'app:core:admin.users', 'user.update'),
            $method($objectId('user'), 'deactivate', 'DELETE', '/api/users/{id}', 'app:core:admin.users', 'user.deactivate'),
            $method($objectId('user'), 'tokens', 'GET', '/api/users/{id}/tokens', 'app:core:user.tokens', 'user.tokens'),
            $method($objectId('user'), 'create_token', 'POST', '/api/users/{id}/tokens', 'app:core:user.tokens', 'user.create_token'),
            $method($objectId('user'), 'revoke_token', 'DELETE', '/api/users/{id}/tokens/{tokenId}', 'app:core:user.tokens', 'user.revoke_token'),
        ];
        $addObject($objectId('user'), 'User', 'bi-people-fill', 'Tenant users, role assignments, support-group memberships group IDs and personal API tokens.', $userFields, $userMethods);

        $groupMethods = [
            $method($objectId('group'), 'browse', 'GET', '/api/groups', 'app:core:groups.read', 'group.browse'),
            $method($objectId('group'), 'create', 'POST', '/api/groups', 'app:core:admin.groups', 'group.create'),
            $method($objectId('group'), 'update', 'PATCH', '/api/groups/{id}', 'app:core:admin.groups', 'group.update'),
            $method($objectId('group'), 'deactivate', 'DELETE', '/api/groups/{id}', 'app:core:admin.groups', 'group.deactivate'),
        ];
        $addObject($objectId('group'), 'Team / group', 'bi-diagram-3-fill', 'Shared teams, groups, hierarchy, managers and members used for assignment, routing and access scopes.', $adminFields, $groupMethods);

        $grantMethods = [
            $method($objectId('access_grant'), 'browse', 'GET', '/api/access-grants', 'app:core:access_grants.manage', 'access_grant.browse'),
            $method($objectId('access_grant'), 'create', 'POST', '/api/access-grants', 'app:core:access_grants.manage', 'access_grant.create'),
            $method($objectId('access_grant'), 'read', 'GET', '/api/access-grants/{id}', 'app:core:access_grants.manage', 'access_grant.read'),
            $method($objectId('access_grant'), 'update', 'PATCH', '/api/access-grants/{id}', 'app:core:access_grants.manage', 'access_grant.update'),
            $method($objectId('access_grant'), 'delete', 'DELETE', '/api/access-grants/{id}', 'app:core:access_grants.manage', 'access_grant.delete'),
        ];
        $addObject($objectId('access_grant'), 'Access grant', 'bi-key-fill', 'Generic tenant-scoped object access grants for app/object/principal ACL rows.', $accessFields, $grantMethods);

        $tenantMethods = [
            $method($objectId('tenant'), 'browse', 'GET', '/api/tenants', 'app:core:tenants.access', 'tenant.browse'),
            $method($objectId('tenant'), 'create', 'POST', '/api/tenants', 'app:core:admin.tenants', 'tenant.create'),
            $method($objectId('tenant'), 'create_demo', 'POST', '/api/tenants/demo', 'app:core:admin.tenants', 'tenant.create_demo'),
            $method($objectId('tenant'), 'clone', 'POST', '/api/tenants/clone', 'app:core:admin.tenants', 'tenant.clone'),
            $method($objectId('tenant'), 'export', 'GET', '/api/tenants/{id}/export', 'app:core:tenants.access', 'tenant.export'),
            $method($objectId('tenant'), 'import', 'POST', '/api/tenants/{id}/import', 'app:core:admin.tenants', 'tenant.import'),
            $method($objectId('tenant'), 'delete', 'POST', '/api/tenants/{id}/delete', 'app:core:admin.tenants', 'tenant.delete'),
            $method($objectId('tenant'), 'update', 'PATCH', '/api/tenants/{id}', 'app:core:tenants.access', 'tenant.update'),
            $method($objectId('tenant'), 'backup', 'POST', '/api/tenants/{id}/backup', 'app:core:admin.storage', 'tenant.backup'),
            $method($objectId('tenant'), 'restore', 'POST', '/api/control/tenants/restore', 'app:core:admin.platform', 'tenant.restore'),
            $method($objectId('control'), 'tenants', 'GET', '/api/control/tenants', 'app:core:admin.platform', 'control.tenants'),
            $method($objectId('control'), 'create_tenant', 'POST', '/api/control/tenants', 'app:core:admin.platform', 'control.create_tenant'),
            $method($objectId('control'), 'update_tenant', 'PATCH', '/api/control/tenants/{id}', 'app:core:admin.platform', 'control.update_tenant'),
            $method($objectId('control'), 'delete_tenant', 'POST', '/api/control/tenants/{id}/delete', 'app:core:admin.platform', 'control.delete_tenant'),
            $method($objectId('control'), 'backup_tenant', 'POST', '/api/control/tenants/{id}/backup', 'app:core:admin.platform', 'control.backup_tenant'),
            $method($objectId('control'), 'storage', 'GET', '/api/control/tenants/{id}/storage', 'app:core:admin.storage', 'control.storage'),
            $method($objectId('control'), 'configure_storage', 'PUT', '/api/control/tenants/{id}/storage', 'app:core:admin.storage', 'control.configure_storage'),
            $method($objectId('control'), 'test_storage', 'POST', '/api/control/tenants/{id}/storage/test', 'app:core:admin.storage', 'control.test_storage'),
            $method($objectId('tenant'), 'storage', 'GET', '/api/tenants/{id}/storage', 'app:core:admin.storage', 'control.storage'),
            $method($objectId('tenant'), 'configure_storage', 'PUT', '/api/tenants/{id}/storage', 'app:core:admin.storage', 'control.configure_storage'),
            $method($objectId('tenant'), 'test_storage', 'POST', '/api/tenants/{id}/storage/test', 'app:core:admin.storage', 'control.test_storage'),
        ];
        $addObject($objectId('tenant'), 'Tenant workspace', 'bi-buildings-fill', 'Tenant workspaces, branding, storage profiles, exports, imports, clones, backups and platform control-plane provisioning.', array_merge($tenantFields, $platformFields), $tenantMethods);
        $objects[] = [
            'id' => $objectId('control'), 'label' => 'Platform control plane', 'icon' => 'bi-sliders', 'scope' => 'platform',
            'description' => 'Explicit platform-realm tenant provisioning, backup/restore and storage control routes.',
            'fields' => $fields(array_merge(['id', 'tenantId', 'status', 'restored', 'backup', 'summary'], $tenantFields)),
            'metadata' => ['target' => 'provider'], 'methods' => $tenantMethods, // placeholder replaced below without tenant methods
        ];
        // Extract control methods onto control object without duplicating paths.
        $controlMethods = array_values(array_filter($tenantMethods, static fn (array $m): bool => str_starts_with((string) ($m['path'] ?? ''), '/api/control/')));
        $tenantOnlyMethods = array_values(array_filter($tenantMethods, static fn (array $m): bool => !str_starts_with((string) ($m['path'] ?? ''), '/api/control/')));
        $objects[count($objects) - 2]['methods'] = $tenantOnlyMethods;
        $objects[count($objects) - 1]['methods'] = $controlMethods;

        $quotaMethods = [
            $method($objectId('tenant_quota'), 'read', 'GET', '/api/tenants/{id}/quotas', 'app:core:tenants.access', 'quota.show'),
            $method($objectId('tenant_quota'), 'update', 'PUT', '/api/tenants/{id}/quotas', 'app:core:tenants.access', 'quota.save'),
        ];
        $addObject($objectId('tenant_quota'), 'Tenant quota', 'bi-speedometer2', 'Tenant user, storage and request quotas/rate-limit configuration.', ['quotas', 'limits', 'current', 'maxUsers', 'maxStorageBytes', 'maxRequestsPerMinute', 'maxJobs'], $quotaMethods);

        $authConfigMethods = [
            $method($objectId('auth_config'), 'read', 'GET', '/api/tenants/{id}/auth-config', 'app:core:admin.auth', 'auth_config.show'),
            $method($objectId('auth_config'), 'update', 'PUT', '/api/tenants/{id}/auth-config', 'app:core:admin.auth', 'auth_config.save'),
        ];
        $addObject($objectId('auth_config'), 'Authentication configuration', 'bi-shield-lock', 'Per-tenant authentication security, password, OIDC and MFA configuration.', ['mfa', 'oidc', 'passwordPolicy', 'session', 'roles', 'providers', 'configured', 'enabled'], $authConfigMethods);

        $directoryMethods = [
            $method($objectId('directory_config'), 'read', 'GET', '/api/tenants/{id}/directory', 'app:core:admin.auth', 'directory.show'),
            $method($objectId('directory_config'), 'update', 'PUT', '/api/tenants/{id}/directory', 'app:core:admin.auth', 'directory.save'),
            $method($objectId('directory_config'), 'role_mappings', 'PUT', '/api/tenants/{id}/directory/role-mappings', 'app:core:admin.auth', 'directory.role_mappings'),
            $method($objectId('directory_config'), 'backend', 'POST', '/api/tenants/{id}/directory/backend', 'app:core:admin.auth', 'directory.backend'),
            $method($objectId('directory_config'), 'test', 'POST', '/api/tenants/{id}/directory/test', 'app:core:admin.auth', 'directory.test'),
            $method($objectId('directory_config'), 'sync_groups', 'POST', '/api/tenants/{id}/directory/sync-groups', 'app:core:admin.auth', 'directory.sync_groups'),
            $method($objectId('directory_config'), 'lookup', 'GET', '/api/directory/users', 'app:core:user.lookup', 'directory.lookup'),
        ];
        $addObject($objectId('directory_config'), 'Directory configuration', 'bi-person-vcard', 'LDAP/Active Directory connection, role mappings, backend switching, tests, group sync and user lookup.', ['host', 'port', 'encryption', 'baseDn', 'bindDn', 'userFilter', 'roleMappings', 'groupSync', 'configured', 'enabled', 'backend', 'users', 'rows'], $directoryMethods);

        $sessionMethods = [
            $method($objectId('auth_session'), 'mfa_status', 'GET', '/api/auth/mfa/status', 'app:core:access', 'auth.mfa_status'),
            $method($objectId('auth_session'), 'mfa_begin', 'POST', '/api/auth/mfa/begin', 'app:core:access', 'auth.mfa_begin'),
            $method($objectId('auth_session'), 'mfa_confirm', 'POST', '/api/auth/mfa/confirm', 'app:core:access', 'auth.mfa_confirm'),
            $method($objectId('auth_session'), 'mfa_disable', 'POST', '/api/auth/mfa/disable', 'app:core:access', 'auth.mfa_disable'),
            $method($objectId('auth_session'), 'sessions', 'GET', '/api/auth/sessions', 'app:core:access', 'auth.sessions'),
            $method($objectId('auth_session'), 'revoke_session', 'DELETE', '/api/auth/sessions/{id}', 'app:core:access', 'auth.revoke_session'),
            $method($objectId('auth_session'), 'revoke_others', 'POST', '/api/auth/sessions/revoke-others', 'app:core:access', 'auth.revoke_others'),
            $method($objectId('auth_session'), 'events', 'GET', '/api/auth/events', 'app:core:access', 'auth.events'),
            $method($objectId('auth_session'), 'context', 'GET', '/api/auth/context', 'app:core:access', 'auth.context'),
            $method($objectId('auth_session'), 'access', 'GET', '/api/auth/access', 'app:core:access', 'auth.access'),
            $method($objectId('auth_session'), 'effective_access', 'GET', '/api/auth/effective-access', 'app:core:access', 'auth.effective_access'),
            $method($objectId('auth_session'), 'switch_tenant', 'POST', '/api/auth/switch-tenant', 'app:core:access', 'auth.switch_tenant'),
        ];
        $addObject($objectId('auth_session'), 'Authentication session', 'bi-person-badge', 'Personal MFA, active sessions, authentication events, context/access catalogs, effective access projection and tenant switching.', array_merge($authFields, ['session', 'csrfToken']), $sessionMethods);

        $tenantSettingsMethods = [
            $method($objectId('platform_app'), 'overview', 'GET', '/api/platform/overview', 'app:core:admin.setup', 'platform.overview'),
            $method($objectId('platform_app'), 'main_app', 'GET', '/api/platform/main-app', 'app:core:access', 'platform.main_app'),
            $method($objectId('platform_app'), 'update_main_app', 'PATCH', '/api/platform/main-app', 'app:core:access', 'platform.update_main_app'),
            $method($objectId('platform_app'), 'update_grants', 'PATCH', '/api/platform/apps/{id}/grants', 'app:core:admin.tenant', 'platform.update_grants'),
            $method($objectId('platform_app'), 'create_credential', 'POST', '/api/platform/apps/{id}/credentials', 'app:core:admin.tenant', 'platform.create_credential'),
            $method($objectId('platform_app'), 'rotate_credential', 'POST', '/api/platform/apps/{id}/credentials/{credentialId}/rotate', 'app:core:admin.tenant', 'platform.rotate_credential'),
            $method($objectId('platform_app'), 'revoke_credential', 'POST', '/api/platform/apps/{id}/credentials/{credentialId}/revoke', 'app:core:admin.tenant', 'platform.revoke_credential'),
            $method($objectId('platform_app'), 'create_endpoint', 'POST', '/api/platform/apps/{id}/provider-endpoints', 'app:core:admin.tenant', 'platform.create_endpoint'),
            $method($objectId('platform_app'), 'update_endpoint', 'PATCH', '/api/platform/apps/{id}/provider-endpoints/{endpointId}', 'app:core:admin.tenant', 'platform.update_endpoint'),
            $method($objectId('platform_app'), 'delete_endpoint', 'DELETE', '/api/platform/apps/{id}/provider-endpoints/{endpointId}', 'app:core:admin.tenant', 'platform.delete_endpoint'),
            $method($objectId('platform_app'), 'plugins', 'GET', '/api/workspace/plugins', 'app:core:access', 'plugin.index'),
            $method($objectId('platform_app'), 'update_plugin', 'PATCH', '/api/workspace/plugins/{id}', 'app:core:admin.tenant', 'plugin.update'),
            $method($objectId('platform_app'), 'exchange_token', 'POST', '/api/platform/app-tokens/exchange', 'app:core:access', 'platform.exchange_token'),
        ];
        $addObject($objectId('platform_app'), 'Workspace application', 'bi-puzzle', 'App manifests, workspace enablement, main-app preference, cross-app grants, service credentials and provider endpoints.', array_merge($platformFields, $authFields, $adminFields), $tenantSettingsMethods);

        $i18nMethods = [
            $method($objectId('i18n_catalog'), 'browse', 'GET', '/api/admin/i18n', 'app:core:admin.i18n', 'i18n.browse'),
            $method($objectId('i18n_catalog'), 'update', 'PATCH', '/api/admin/i18n/{locale}', 'app:core:admin.i18n', 'i18n.update'),
            $method($objectId('i18n_catalog'), 'update_put', 'PUT', '/api/admin/i18n/{locale}', 'app:core:admin.i18n', 'i18n.update'),
        ];
        $addObject($objectId('i18n_catalog'), 'Translation catalog', 'bi-translate', 'Installation-wide browser message catalogs, completeness states and locale editor.', array_merge($authFields, ['locale', 'locales', 'catalogs', 'keys', 'missing', 'stub', 'mismatch']), $i18nMethods);

        $formMethods = [
            $method($objectId('form_template'), 'read', 'GET', '/api/meta/forms/{name}', 'app:core:access', 'meta.form'),
        ];
        $addObject($objectId('form_template'), 'Form template', 'bi-ui-checks', 'Data-driven JSON form templates exposed to browser forms.', ['name', 'title', 'description', 'fields', 'sections', 'submitLabel', 'actions'], $formMethods);

        $dataMethods = [
            $method($objectId('data_admin_catalog'), 'catalog', 'GET', '/api/data-admin/catalog', 'app:core:data.manage', 'data_admin.catalog'),
            $method($objectId('data_list'), 'browse', 'GET', '/api/lists', 'app:core:data.manage', 'data_list.browse'),
            $method($objectId('data_list'), 'create', 'POST', '/api/lists', 'app:core:data.manage', 'data_list.create'),
            $method($objectId('data_list'), 'update', 'PATCH', '/api/lists/{listKey}/{id}', 'app:core:data.manage', 'data_list.update'),
            $method($objectId('data_list'), 'deactivate', 'DELETE', '/api/lists/{listKey}/{id}', 'app:core:data.manage', 'data_list.deactivate'),
            $method($objectId('data_change'), 'browse', 'GET', '/api/data-changes', 'app:core:data.manage', 'data_change.browse'),
            $method($objectId('data_change'), 'log', 'GET', '/api/data-management-log', 'app:core:data.manage', 'data_change.log'),
            $method($objectId('data_change'), 'approve', 'POST', '/api/data-changes/{id}/approve', 'app:core:data.approve', 'data_change.approve'),
            $method($objectId('data_change'), 'reject', 'POST', '/api/data-changes/{id}/reject', 'app:core:data.approve', 'data_change.reject'),
        ];
        $addObject($objectId('data_admin_catalog'), 'Data administration catalog', 'bi-database-gear', 'Shared data-admin catalog of contributed resources and option lists.', $dataFields, array_values(array_filter($dataMethods, static fn (array $m): bool => $m['path'] === '/api/data-admin/catalog')));
        $addObject($objectId('data_list'), 'Data list entry', 'bi-list-ul', 'Shared tenant option lists and controlled vocabulary entries.', $dataFields, array_values(array_filter($dataMethods, static fn (array $m): bool => str_starts_with((string) $m['path'], '/api/lists'))));
        $addObject($objectId('data_change'), 'Data change request', 'bi-check2-square', 'Maker-checker data administration change requests, decisions and management audit log.', $dataFields, array_values(array_filter($dataMethods, static fn (array $m): bool => str_starts_with((string) $m['path'], '/api/data-changes') || str_starts_with((string) $m['path'], '/api/data-management-log'))));

        $mailAccountMethods = [
            $method($objectId('mail_account'), 'browse', 'GET', '/api/mail-queues', 'app:core:admin.mail', 'mail_account.browse'),
            $method($objectId('mail_account'), 'create', 'POST', '/api/mail-queues', 'app:core:admin.mail', 'mail_account.create'),
            $method($objectId('mail_account'), 'export', 'GET', '/api/mail-queues/export', 'app:core:admin.mail', 'mail_account.export'),
            $method($objectId('mail_account'), 'import', 'POST', '/api/mail-queues/import', 'app:core:admin.mail', 'mail_account.import'),
            $method($objectId('mail_account'), 'update', 'PATCH', '/api/mail-queues/{id}', 'app:core:admin.mail', 'mail_account.update'),
            $method($objectId('mail_account'), 'browse_alias', 'GET', '/api/mail-accounts', 'app:core:admin.mail', 'mail_account.browse'),
            $method($objectId('mail_account'), 'export_alias', 'GET', '/api/mail-accounts/export', 'app:core:admin.mail', 'mail_account.export'),
            $method($objectId('mail_account'), 'import_alias', 'POST', '/api/mail-accounts/import', 'app:core:admin.mail', 'mail_account.import'),
            $method($objectId('mail_account'), 'create_alias', 'POST', '/api/mail-accounts', 'app:core:admin.mail', 'mail_account.create'),
            $method($objectId('mail_account'), 'update_alias', 'PATCH', '/api/mail-accounts/{id}', 'app:core:admin.mail', 'mail_account.update'),
            $method($objectId('mail_agent'), 'agents', 'GET', '/api/mail-agents', 'app:core:admin.mail', 'mail_agent.agents'),
            $method($objectId('mail_agent'), 'setup', 'GET', '/api/mail-agent/setup', 'app:core:admin.mail', 'mail_agent.setup'),
            $method($objectId('mail_agent'), 'queues', 'GET', '/api/agent/mail/queues', 'app:core:mail.agent', 'mail_agent.queues'),
            $method($objectId('mail_agent'), 'lease', 'POST', '/api/agent/mail/lease', 'app:core:mail.agent', 'mail_agent.lease'),
            $method($objectId('mail_agent'), 'ack', 'POST', '/api/agent/mail/messages/{id}/ack', 'app:core:mail.agent', 'mail_agent.ack'),
            $method($objectId('mail_agent'), 'fail', 'POST', '/api/agent/mail/messages/{id}/fail', 'app:core:mail.agent', 'mail_agent.fail'),
            $method($objectId('mail_agent'), 'bounce', 'POST', '/api/agent/mail/bounce', 'app:core:mail.agent', 'mail_agent.bounce'),
            $method($objectId('mail_agent'), 'heartbeat', 'POST', '/api/agent/mail/heartbeat', 'app:core:mail.agent', 'mail_agent.heartbeat'),
            $method($objectId('mail_agent'), 'inbound', 'POST', '/api/agent/mail/inbound', 'app:core:mail.agent', 'mail_agent.inbound'),
        ];
        $addObject($objectId('mail_account'), 'Mail account', 'bi-envelope-arrow-up-fill', 'Central tenant mail accounts/queues, outbound/inbound capabilities, export/import.', $mailFields, array_values(array_filter($mailAccountMethods, static fn (array $m): bool => str_contains((string) $m['path'], '/mail-queue') || str_contains((string) $m['path'], '/mail-account'))));
        $addObject($objectId('mail_agent'), 'Mail delivery agent', 'bi-hdd-network', 'Mail agent setup blueprint, registered agents and queue lease/ack/fail/bounce/heartbeat/inbound protocol.', $mailFields, array_values(array_filter($mailAccountMethods, static fn (array $m): bool => str_contains((string) $m['path'], 'mail-agent') || str_contains((string) $m['path'], '/agent/mail'))));

        $outboxMethods = [
            $method($objectId('outbox_message'), 'browse', 'GET', '/api/notifications', 'app:core:admin.notifications', 'outbox.browse'),
            $method($objectId('outbox_message'), 'retry', 'POST', '/api/notifications/{id}/retry', 'app:core:admin.notifications', 'outbox.retry'),
            $method($objectId('user_notification'), 'browse', 'GET', '/api/me/notifications', 'app:core:access', 'user_notification.browse'),
            $method($objectId('user_notification'), 'read_all', 'POST', '/api/me/notifications/read-all', 'app:core:access', 'user_notification.read_all'),
            $method($objectId('user_notification'), 'read', 'POST', '/api/me/notifications/{id}/read', 'app:core:access', 'user_notification.read'),
        ];
        $addObject($objectId('outbox_message'), 'Outbox message', 'bi-envelope-check-fill', 'Transactional email outbox review and retry.', $mailFields, array_values(array_filter($outboxMethods, static fn (array $m): bool => str_starts_with((string) $m['path'], '/api/notifications') && !str_contains((string) $m['path'], '/settings'))));
        $addObject($objectId('user_notification'), 'Personal notification', 'bi-bell-fill', 'Per-user in-app notification inbox and read state.', ['type', 'title', 'body', 'actionHref', 'readAt', 'unreadCount', 'actorName', 'reference', 'params'], array_values(array_filter($outboxMethods, static fn (array $m): bool => str_starts_with((string) $m['path'], '/api/me/notifications'))));

        $webhookMethods = [
            $method($objectId('webhook_subscription'), 'overview', 'GET', '/api/webhooks', 'app:core:admin.integrations', 'webhook.overview'),
            $method($objectId('webhook_subscription'), 'browse', 'GET', '/api/webhooks/subscriptions', 'app:core:admin.integrations', 'webhook.subscriptions'),
            $method($objectId('webhook_subscription'), 'create', 'POST', '/api/webhooks/subscriptions', 'app:core:admin.integrations', 'webhook.create'),
            $method($objectId('webhook_subscription'), 'read', 'GET', '/api/webhooks/subscriptions/{id}', 'app:core:admin.integrations', 'webhook.show'),
            $method($objectId('webhook_subscription'), 'update', 'PATCH', '/api/webhooks/subscriptions/{id}', 'app:core:admin.integrations', 'webhook.update'),
            $method($objectId('webhook_subscription'), 'delete', 'DELETE', '/api/webhooks/subscriptions/{id}', 'app:core:admin.integrations', 'webhook.delete'),
            $method($objectId('webhook_subscription'), 'test', 'POST', '/api/webhooks/subscriptions/{id}/test', 'app:core:admin.integrations', 'webhook.test'),
            $method($objectId('webhook_delivery'), 'browse', 'GET', '/api/webhooks/deliveries', 'app:core:admin.integrations', 'webhook.deliveries'),
            $method($objectId('webhook_delivery'), 'retry', 'POST', '/api/webhooks/deliveries/{id}/retry', 'app:core:admin.integrations', 'webhook.retry'),
            $method($objectId('webhook_event'), 'browse', 'GET', '/api/webhooks/events', 'app:core:events.read', 'webhook.events'),
            $method($objectId('webhook_event'), 'replay', 'POST', '/api/webhooks/events/{eventId}/replay', 'app:core:admin.integrations', 'webhook.replay'),
        ];
        $addObject($objectId('webhook_subscription'), 'Webhook subscription', 'bi-broadcast', 'Signed outbound webhook subscriptions, test pings and overview.', array_merge($webhookFields, ['secretConfigured']), array_values(array_filter($webhookMethods, static fn (array $m): bool => str_starts_with((string) $m['path'], '/api/webhooks') && !str_starts_with((string) $m['path'], '/api/webhooks/deliveries') && !str_starts_with((string) $m['path'], '/api/webhooks/events'))));
        $addObject($objectId('webhook_delivery'), 'Webhook delivery', 'bi-send-check', 'Outbound webhook delivery attempts and retry.', $webhookFields, array_values(array_filter($webhookMethods, static fn (array $m): bool => str_starts_with((string) $m['path'], '/api/webhooks/deliveries'))));
        $addObject($objectId('webhook_event'), 'Domain event', 'bi-activity', 'Tenant domain event stream and replay.', $webhookFields, array_values(array_filter($webhookMethods, static fn (array $m): bool => str_starts_with((string) $m['path'], '/api/webhooks/events'))));

        $scimMethods = [
            $method($objectId('scim_user'), 'browse', 'GET', '/api/scim/v2/Users', 'app:core:scim.provision', 'scim.users'),
            $method($objectId('scim_user'), 'create', 'POST', '/api/scim/v2/Users', 'app:core:scim.provision', 'scim.create_user'),
            $method($objectId('scim_user'), 'read', 'GET', '/api/scim/v2/Users/{id}', 'app:core:scim.provision', 'scim.get_user'),
            $method($objectId('scim_user'), 'replace', 'PUT', '/api/scim/v2/Users/{id}', 'app:core:scim.provision', 'scim.replace_user'),
            $method($objectId('scim_user'), 'patch', 'PATCH', '/api/scim/v2/Users/{id}', 'app:core:scim.provision', 'scim.patch_user'),
            $method($objectId('scim_user'), 'delete', 'DELETE', '/api/scim/v2/Users/{id}', 'app:core:scim.provision', 'scim.delete_user'),
            $method($objectId('scim_group'), 'browse', 'GET', '/api/scim/v2/Groups', 'app:core:scim.provision', 'scim.groups'),
            $method($objectId('scim_group'), 'create', 'POST', '/api/scim/v2/Groups', 'app:core:scim.provision', 'scim.create_group'),
            $method($objectId('scim_group'), 'read', 'GET', '/api/scim/v2/Groups/{id}', 'app:core:scim.provision', 'scim.get_group'),
            $method($objectId('scim_group'), 'replace', 'PUT', '/api/scim/v2/Groups/{id}', 'app:core:scim.provision', 'scim.replace_group'),
            $method($objectId('scim_group'), 'patch', 'PATCH', '/api/scim/v2/Groups/{id}', 'app:core:scim.provision', 'scim.patch_group'),
            $method($objectId('scim_group'), 'delete', 'DELETE', '/api/scim/v2/Groups/{id}', 'app:core:scim.provision', 'scim.delete_group'),
        ];
        $addObject($objectId('scim_user'), 'SCIM user', 'bi-person-vcard-fill', 'SCIM 2.0 user provisioning resources.', $scimFields, array_values(array_filter($scimMethods, static fn (array $m): bool => str_contains((string) $m['path'], '/Users'))));
        $addObject($objectId('scim_group'), 'SCIM group', 'bi-people-fill', 'SCIM 2.0 group provisioning resources.', $scimFields, array_values(array_filter($scimMethods, static fn (array $m): bool => str_contains((string) $m['path'], '/Groups'))));

        $federationMethods = [
            $method($objectId('federation_peer'), 'identity', 'GET', '/api/federation/identity', 'app:core:federation.manage', 'federation.identity'),
            $method($objectId('federation_peer'), 'browse', 'GET', '/api/federation/peers', 'app:core:federation.manage', 'federation.peers'),
            $method($objectId('federation_peer'), 'create', 'POST', '/api/federation/peers', 'app:core:federation.manage', 'federation.create_peer'),
            $method($objectId('federation_peer'), 'read', 'GET', '/api/federation/peers/{id}', 'app:core:federation.manage', 'federation.show_peer'),
            $method($objectId('federation_peer'), 'update', 'PATCH', '/api/federation/peers/{id}', 'app:core:federation.manage', 'federation.update_peer'),
            $method($objectId('federation_peer'), 'delete', 'DELETE', '/api/federation/peers/{id}', 'app:core:federation.manage', 'federation.delete_peer'),
            $method($objectId('federation_peer'), 'handshake', 'POST', '/api/federation/peers/{id}/handshake', 'app:core:federation.manage', 'federation.handshake'),
            $method($objectId('federation_peer'), 'rotate_credential', 'POST', '/api/federation/peers/{id}/rotate-credential', 'app:core:federation.manage', 'federation.rotate_credential'),
            $method($objectId('federation_peer'), 'revoke_credential', 'POST', '/api/federation/peers/{id}/revoke-credential', 'app:core:federation.manage', 'federation.revoke_credential'),
            $method($objectId('federation_peer'), 'call', 'POST', '/api/federation/peers/{id}/call', 'app:core:federation.manage', 'federation.call_peer'),
            $method($objectId('external_reference'), 'browse', 'GET', '/api/federation/external-references', 'app:core:federation.manage', 'external_reference.browse'),
            $method($objectId('external_reference'), 'create', 'POST', '/api/federation/external-references', 'app:core:federation.manage', 'external_reference.create'),
            $method($objectId('external_reference'), 'read', 'GET', '/api/federation/external-references/{id}', 'app:core:federation.manage', 'external_reference.read'),
            $method($objectId('external_reference'), 'delete', 'DELETE', '/api/federation/external-references/{id}', 'app:core:federation.manage', 'external_reference.delete'),
            $method($objectId('external_reference'), 'refresh', 'POST', '/api/federation/external-references/{id}/refresh', 'app:core:federation.manage', 'external_reference.refresh'),
        ];
        $addObject($objectId('federation_peer'), 'Federation peer', 'bi-diagram-2-fill', 'Connected installation peer registry, credentials, handshake and peer calls.', array_merge($platformFields, ['peerId', 'trusted', 'lastHandshakeAt']), array_values(array_filter($federationMethods, static fn (array $m): bool => str_contains((string) $m['path'], '/peers') || str_ends_with((string) $m['path'], '/identity'))));
        $addObject($objectId('external_reference'), 'External reference', 'bi-link-45deg', 'Cross-install external object references.', array_merge($platformFields, ['canonical', 'syncStatus']), array_values(array_filter($federationMethods, static fn (array $m): bool => str_contains((string) $m['path'], 'external-references'))));

        // Explicit routes: setup/auth/public/privacy-provider boundaries.
        $routes = [];
        $route = static function (string $id, string $httpMethod, string $path, string $classification, string $description, array $meta = []) use (&$routes, $routeHandler): void {
            $routes[] = [
                'id' => 'app:core:route.' . $id,
                'httpMethod' => $httpMethod,
                'path' => $path,
                'classification' => $classification,
                'handler' => $routeHandler($id),
                'description' => $description,
                'metadata' => array_merge(['routeId' => $id], $meta),
            ];
        };
        $route('health', 'GET', '/api/health', 'public', 'Public deployment health summary.');
        $route('health_live', 'GET', '/api/health/live', 'public', 'Public liveness probe.');
        $route('health_ready', 'GET', '/api/health/ready', 'public', 'Public readiness probe.');
        $route('setup_status', 'GET', '/api/setup/status', 'public', 'Public setup/installation status.');
        $route('setup_complete', 'POST', '/api/setup/complete', 'public', 'First-run setup completion.');
        $route('auth_session', 'GET', '/api/auth/session', 'public', 'Public session bootstrap and login context.');
        $route('auth_tenants', 'GET', '/api/auth/tenants', 'public', 'Public active tenant directory for login.');
        $route('auth_login', 'POST', '/api/auth/login', 'public', 'Password login.');
        $route('auth_logout', 'POST', '/api/auth/logout', 'public', 'Logout current session.');
        $route('auth_forgot', 'POST', '/api/auth/password/forgot', 'public', 'Password-reset request.');
        $route('auth_reset', 'POST', '/api/auth/password/reset', 'public', 'Password reset/invite acceptance by token.');
        $route('auth_invite', 'POST', '/api/auth/invite/accept', 'public', 'Invitation acceptance alias.');
        $route('auth_mfa_verify', 'POST', '/api/auth/mfa/verify', 'public', 'MFA login challenge verification.');
        $route('auth_oidc_start', 'GET', '/api/auth/oidc/start', 'public', 'OIDC sign-in start.');
        $route('auth_oidc_callback', 'GET', '/api/auth/oidc/callback', 'public', 'OIDC callback.');
        $route('identity_providers', 'GET', '/api/auth/identity/providers', 'public', 'Public trusted identity-provider discovery.');
        $route('identity_exchange', 'POST', '/api/auth/identity/exchange', 'public', 'Trusted IdP assertion exchange.');
        $route('standalone_bootstrap', 'GET', '/api/standalone/apps/{appId}/bootstrap', 'public', 'Standalone app bootstrap contract.');
        $route('standalone_health', 'GET', '/api/standalone/apps/{appId}/health', 'public', 'Standalone app health.');
        $route('standalone_start', 'GET', '/api/auth/standalone/start', 'public', 'Standalone OIDC start.');
        $route('standalone_token', 'POST', '/api/auth/standalone/token', 'public', 'Standalone token exchange.');
        $route('standalone_refresh', 'POST', '/api/auth/standalone/refresh', 'public', 'Standalone token refresh.');
        $route('standalone_revoke', 'POST', '/api/auth/standalone/revoke', 'public', 'Standalone token revocation.');
        $route('app_token_client_credentials', 'POST', '/api/platform/app-tokens/client-credentials', 'public', 'App client-credentials token issuance (Basic client auth).');
        $route('provider_handshake', 'GET', '/api/provider/{version}/{provider}/handshake', 'provider', 'Delegated provider API version handshake.', ['delegatedAnyProvider' => true, 'actorless' => true]);
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            $route('provider_operation_' . strtolower($verb), $verb, '/api/provider/{version}/{provider}/{operation}', 'provider', 'Versioned delegated provider operation dispatch.', ['delegatedAnyProvider' => true, 'actorless' => true]);
            $route('app_operation_' . strtolower($verb), $verb, '/api/apps/{provider}/{operation}', 'provider', 'Legacy delegated app provider operation alias.', ['delegatedAnyProvider' => true, 'actorless' => true]);
        }

        $screen = static function (string $id, string $object, string $kind, string $title, string $subtitle, array $metadata, array $extra = []): array {
            return array_merge(['id' => 'app:core:screen.' . $id, 'object' => $object, 'kind' => $kind, 'title' => $title, 'subtitle' => $subtitle, 'metadata' => $metadata], $extra);
        };
        $nav = static fn (string $group, string $key, string $label, string $icon, int $order): array => [
            'group' => $group, 'key' => $key, 'label' => $label, 'icon' => $icon, 'order' => $order,
        ];
        $slot = static fn (string $id, string $component, string $label): array => [
            'id' => $id, 'region' => 'main', 'component' => $component, 'kind' => 'custom', 'label' => $label, 'metadata' => [],
        ];
        $screens = [
            $screen('admin_overview', $objectId('platform_app'), 'custom', 'Administration overview', 'Installation and tenant administration overview', [
                'route' => '/admin/overview', 'operation' => 'overview', 'nav' => $nav('administration', 'overview', 'Overview', 'bi-grid-1x2', 10),
            ], ['slots' => [$slot('core_admin_overview_page', 'core-admin-overview', 'Administration overview')]]),
            $screen('admin_root', $objectId('platform_app'), 'custom', 'Administration', 'Installation and tenant administration', [
                'route' => '/admin', 'operation' => 'overview',
            ], ['slots' => [$slot('core_admin_root_page', 'core-admin-overview', 'Administration')]]),
            $screen('admin_auth', $objectId('auth_config'), 'custom', 'Authentication', 'Authentication handler, directory and sign-in configuration', [
                'route' => '/admin/auth', 'operation' => 'read', 'nav' => $nav('administration', 'auth', 'Authentication', 'bi-shield-lock', 20),
            ], ['slots' => [$slot('core_admin_auth_page', 'core-admin-auth', 'Authentication administration')]]),
            $screen('admin_apps', $objectId('platform_app'), 'custom', 'Apps & plugins', 'Workspace applications, grants, credentials and endpoints', [
                'route' => '/admin/apps', 'operation' => 'update_plugin', 'nav' => $nav('administration', 'apps', 'Apps & plugins', 'bi-puzzle', 30),
            ], ['slots' => [$slot('core_admin_apps_page', 'core-admin-apps', 'Apps and plugins administration')]]),
            $screen('admin_tenants', $objectId('tenant'), 'custom', 'Tenants', 'Tenant workspaces, provisioning, import/export and deletion', [
                'route' => '/admin/tenants', 'operation' => 'browse', 'nav' => $nav('administration', 'tenants', 'Tenants', 'bi-buildings-fill', 40),
            ], ['slots' => [$slot('core_admin_tenants_page', 'core-admin-tenants', 'Tenant administration')]]),
            $screen('admin_users', $objectId('user'), 'custom', 'Users & roles', 'Users, role assignments, groups and API tokens', [
                'route' => '/admin/users', 'operation' => 'browse', 'nav' => $nav('administration', 'users', 'Users & roles', 'bi-people-fill', 50),
            ], ['slots' => [$slot('core_admin_users_page', 'core-admin-users', 'User administration')]]),
            $screen('admin_storage', $objectId('tenant'), 'custom', 'Storage', 'Tenant storage driver, profile and connection testing', [
                'route' => '/admin/storage', 'operation' => 'storage', 'nav' => $nav('administration', 'storage', 'Storage', 'bi-hdd-network', 60),
            ], ['slots' => [$slot('core_admin_storage_page', 'core-admin-storage', 'Tenant storage administration')]]),
            $screen('admin_integrations', $objectId('webhook_subscription'), 'custom', 'Integrations & webhooks', 'Outbound webhook subscriptions, deliveries and event replay', [
                'route' => '/admin/integrations', 'operation' => 'overview', 'nav' => $nav('administration', 'integrations', 'Integrations & webhooks', 'bi-broadcast', 70),
            ], ['slots' => [$slot('core_admin_integrations_page', 'core-admin-integrations', 'Integrations administration')]]),
            $screen('admin_mail', $objectId('mail_account'), 'custom', 'Mail accounts & delivery agents', 'Mail accounts, delivery agents and agent setup blueprints', [
                'route' => '/admin/mail', 'operation' => 'browse', 'nav' => $nav('messaging', 'mail', 'Mail accounts & delivery agents', 'bi-envelope-arrow-up-fill', 80),
            ], ['slots' => [$slot('core_admin_mail_page', 'core-admin-mail', 'Mail accounts administration')]]),
            $screen('admin_notifications', $objectId('outbox_message'), 'custom', 'Outbox & email log', 'Transactional email outbox review and retry', [
                'route' => '/admin/notifications', 'operation' => 'browse', 'nav' => $nav('messaging', 'notifications', 'Outbox & email log', 'bi-envelope-check-fill', 90),
            ], ['slots' => [$slot('core_admin_notifications_page', 'core-admin-notifications', 'Outbox administration')]]),
            $screen('admin_notification_settings', $objectId('platform_app'), 'custom', 'Notification bindings', 'Default and per-queue mail account bindings', [
                'route' => '/admin/notification-settings', 'operation' => 'overview', 'nav' => $nav('messaging', 'notification_settings', 'Notification bindings', 'bi-envelope-at-fill', 100),
            ], ['slots' => [$slot('core_admin_notification_settings_page', 'core-admin-notification-settings', 'Notification settings')]]),
            $screen('admin_i18n', $objectId('i18n_catalog'), 'custom', 'Translations', 'Installation translation catalog editor', [
                'route' => '/admin/i18n', 'operation' => 'browse', 'nav' => $nav('installation', 'i18n', 'Translations', 'bi-translate', 110),
            ], ['slots' => [$slot('core_admin_i18n_page', 'core-admin-i18n', 'Translation catalog administration')]]),
            $screen('data_categories', $objectId('data_admin_catalog'), 'custom', 'Data management', 'Categories, data resources, option lists and maker-checker approvals', [
                'route' => '/data', 'operation' => 'catalog', 'nav' => $nav('data', 'data', 'Data management', 'bi-tags-fill', 120),
            ], ['slots' => [$slot('core_data_categories_page', 'core-data-categories', 'Data administration')]]),
            $screen('data_groups', $objectId('group'), 'custom', 'Teams & groups', 'Shared teams, hierarchy, managers and members', [
                'route' => '/data/groups', 'operation' => 'update', 'nav' => $nav('data', 'groups', 'Teams & groups', 'bi-diagram-3-fill', 130),
            ], ['slots' => [$slot('core_data_groups_page', 'core-data-groups', 'Team and group administration')]]),
            $screen('account_security', $objectId('auth_session'), 'custom', 'Account security', 'MFA enrollment, recovery codes and active sessions', [
                'route' => '/account/security', 'operation' => 'mfa_status',
            ], ['slots' => [$slot('core_account_security_page', 'core-account-security', 'Account security')]]),
            $screen('privacy', $objectId('auth_session'), 'custom', 'Privacy & data', 'Public privacy request intake, signed status links and privacy information', [
                'route' => '/privacy', 'operation' => 'context',
            ], ['slots' => [$slot('core_privacy_page', 'core-privacy', 'Privacy and data')]]),
        ];

        return [
            'appId' => 'core',
            'schemaVersion' => 1,
            'modelVersion' => '2027.01',
            'objects' => $objects,
            'capabilities' => $capabilities,
            'rolePacks' => $rolePacks,
            'roleSlots' => [],
            'attributes' => $attributeDefs,
            'relations' => $relationDefs,
            'contextProviders' => $contextProviderDefs,
            'screens' => $screens,
            'routes' => $routes,
            'metadata' => [
                'apiPrefix' => '/api',
                'label' => 'Administration',
                'brand' => 'Administration',
                'icon' => 'bi-gear-wide-connected',
                'landing' => 'app:core:screen.admin_overview',
                'navigationGroups' => [
                    ['id' => 'administration', 'label' => 'Administration', 'icon' => 'bi-gear-wide-connected', 'order' => 10],
                    ['id' => 'installation', 'label' => 'Installation', 'icon' => 'bi-buildings', 'order' => 20],
                    ['id' => 'messaging', 'label' => 'Messaging', 'icon' => 'bi-envelope', 'order' => 30],
                    ['id' => 'data', 'label' => 'Data', 'icon' => 'bi-database', 'order' => 40],
                ],
            ],
        ];
    }
}
