<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\AuthorizationDecisionDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Support\Roles;

/**
 * Core kernel, platform, mail, i18n and data-administration policy descriptors.
 * Identity safeguards, tenant scoping, maker-checker and app grant/token
 * composition are evaluated through AuthorizationService decisions.
 */
final class CorePolicies
{
    /** @return array<string, mixed> */
    public static function tenantObject(string $tenantId, string $id = 'tenant'): array
    {
        return ['id' => $id, 'targetTenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function webhookObject(string $tenantId, string $id = 'webhooks'): array
    {
        return ['id' => $id, 'tenantId' => $tenantId, 'targetTenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function userObject(array $user): array
    {
        return [
            'id' => (string) ($user['id'] ?? ''),
            'tenantId' => array_key_exists('tenantId', $user) && $user['tenantId'] !== null ? (string) $user['tenantId'] : null,
            'userId' => (string) ($user['id'] ?? ''),
            'accountType' => (string) ($user['accountType'] ?? 'person'),
            'apiOnly' => (bool) ($user['apiOnly'] ?? false),
            'isMaster' => !empty($user['isMaster']),
            'isTenantAdmin' => !empty($user['isTenantAdmin']),
            'adminArea' => 'users',
        ];
    }

    public static function areaObject(string $tenantId, string $area, string $id = 'area'): array
    {
        return ['id' => $id, 'tenantId' => $tenantId, 'targetTenantId' => $tenantId, 'adminArea' => $area];
    }

    public static function auditObject(string $tenantId): array
    {
        return self::areaObject($tenantId, 'audit', 'audit');
    }

    /** True when the actor holds a delegated admin assignment for this bounded area. */
    public static function hasDelegatedArea(AuthContextDTO $ctx, string $area, string $permission): bool
    {
        if (!$ctx->tokenAllows($permission)) {
            return false;
        }
        foreach (($ctx->user?->assignments ?? []) as $assignment) {
            if ($assignment->scopeType !== RoleAssignmentDTO::SCOPE_ADMIN_AREA || $assignment->scopeId !== $area) {
                continue;
            }
            if ($ctx->roleAllows($assignment->role, $permission)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    public static function tokenObject(string $tenantId, string $userId, string $tokenId = ''): array
    {
        return ['id' => $tokenId !== '' ? $tokenId : 'token', 'tenantId' => $tenantId, 'userId' => $userId];
    }

    /** @return array<string, mixed> */
    public static function directoryObject(string $tenantId, string $id = 'directory'): array
    {
        return ['id' => $id, 'targetTenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function dataAdminResourceObject(string $tenantId, array $resource): array
    {
        return [
            'id' => (string) ($resource['id'] ?? 'resource'),
            'tenantId' => $tenantId,
            'kind' => (string) ($resource['kind'] ?? 'resource'),
            'managePermissions' => array_values((array) ($resource['managePermissions'] ?? [])),
            'submitPermissions' => array_values((array) ($resource['submitPermissions'] ?? ($resource['managePermissions'] ?? []))),
            'viewPermissions' => array_values((array) ($resource['viewPermissions'] ?? [])),
            'approvePermissions' => array_values((array) ($resource['approvePermissions'] ?? ['core:data.approve', 'app:tiny_tickets:data.approve'])),
            'approval' => (bool) ($resource['approval'] ?? true),
            'actions' => array_keys((array) ($resource['actions'] ?? [])),
        ];
    }

    /** @return array<string, mixed> */
    public static function dataAdminOptionListObject(string $tenantId, array $definition): array
    {
        return [
            'id' => (string) ($definition['key'] ?? $definition['id'] ?? 'option_list'),
            'tenantId' => $tenantId,
            'kind' => 'option_list',
            'managePermissions' => array_values((array) ($definition['managePermissions'] ?? [])),
            'viewPermissions' => array_values((array) ($definition['viewPermissions'] ?? [])),
            'approvePermissions' => array_values((array) ($definition['approvePermissions'] ?? [])),
            'actions' => array_values((array) ($definition['actions'] ?? [])),
        ];
    }

    /** @return array<string, mixed> */
    public static function appCallObject(
        string $callingApp,
        string $providerApp,
        array $requiredScopes,
        array $grantScopes,
        array $tokenScopes,
        bool $isAppToken,
        ?string $actualCallingApp = null,
        ?string $actualProviderApp = null,
    ): array {
        return [
            'id' => $callingApp . ':' . $providerApp,
            'callingApp' => $callingApp,
            'providerApp' => $providerApp,
            'actualCallingApp' => $actualCallingApp,
            'actualProviderApp' => $actualProviderApp,
            'requiredScopes' => array_values(array_map('strval', $requiredScopes)),
            'grantScopes' => array_values(array_map('strval', $grantScopes)),
            'tokenScopes' => array_values(array_map('strval', $tokenScopes)),
            'isAppToken' => $isAppToken,
        ];
    }

    /** @return array<string, mixed> */
    public static function policy(): array
    {
        $cap = static fn (array $permissions, bool $skipTokenCheck = false): array => [
            'permissions' => array_values(array_unique($permissions)),
            'capabilityOnly' => true,
            'skipTokenCheck' => $skipTokenCheck,
        ];
        $free = ['permissions' => [], 'capabilityOnly' => true, 'skipTokenCheck' => true];
        $masterOnly = $cap([], true);
        $tenantAdmin = $cap(['core:admin.tenant']);
        $webhookAdmin = $cap(['core:admin.integrations', 'core:admin.tenant']);
        $webhookEventRead = $cap(['core:events.read', 'core:admin.integrations', 'core:admin.tenant']);
        $tenantScoped = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return null;
            }
            $tenantId = (string) ($obj['targetTenantId'] ?? $obj['tenantId'] ?? '');
            if ($tenantId === '' || $ctx->isMasterAdmin()) {
                return null;
            }
            return $tenantId === $ctx->tenant->id ? null : false;
        };
        $masterConstraint = static function ($ctx, $obj) {
            return $ctx->isPlatformAdmin() ? null : false;
        };
        $platformSetup = static function ($ctx, $obj): bool {
            return $ctx->isPlatformAdmin() || $ctx->hasRole(Roles::TENANT_ADMIN) || $ctx->hasRole('core:delegated_admin');
        };
        $resourceManage = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            $list = is_array($obj['managePermissions'] ?? null) ? $obj['managePermissions'] : [];
            return $ctx->isMasterAdmin() || ($list !== [] && $ctx->canAny($list));
        };
        $resourceView = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            $view = is_array($obj['viewPermissions'] ?? null) ? $obj['viewPermissions'] : [];
            $manage = is_array($obj['managePermissions'] ?? null) ? $obj['managePermissions'] : [];
            return $ctx->isMasterAdmin() || $ctx->canAny($view) || $ctx->canAny($manage);
        };
        $resourceApprove = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            $list = is_array($obj['approvePermissions'] ?? null) && $obj['approvePermissions'] !== []
                ? $obj['approvePermissions']
                : ['core:data.approve', 'app:tiny_tickets:data.approve'];
            return $ctx->isMasterAdmin() || $ctx->hasRole(Roles::DATA_MANAGER) || $ctx->canAny($list);
        };
        $resourceSubmit = static function ($ctx, $obj) use ($resourceApprove, $resourceManage) {
            if (!is_array($obj)) {
                return false;
            }
            if ($resourceApprove($ctx, $obj) || $resourceManage($ctx, $obj)) {
                return true;
            }
            $list = is_array($obj['submitPermissions'] ?? null) && $obj['submitPermissions'] !== []
                ? $obj['submitPermissions']
                : (is_array($obj['managePermissions'] ?? null) ? $obj['managePermissions'] : []);
            return $ctx->isMasterAdmin() || ($list !== [] && $ctx->canAny($list));
        };
        $optionView = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            $view = is_array($obj['viewPermissions'] ?? null) ? $obj['viewPermissions'] : [];
            $manage = is_array($obj['managePermissions'] ?? null) ? $obj['managePermissions'] : [];
            return $ctx->isMasterAdmin() || $ctx->canAny($view) || $ctx->canAny($manage);
        };
        $optionManage = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            $manage = is_array($obj['managePermissions'] ?? null) ? $obj['managePermissions'] : [];
            return $ctx->isMasterAdmin() || ($manage !== [] && $ctx->canAny($manage));
        };
        $optionAction = static function (string $action) use ($optionManage): callable {
            return static function ($ctx, $obj) use ($action, $optionManage) {
                if (!$optionManage($ctx, $obj)) {
                    return false;
                }
                $actions = is_array($obj['actions'] ?? null) ? $obj['actions'] : [];
                return in_array($action, $actions, true);
            };
        };
        $catalogRead = static function ($ctx, $obj) use ($resourceView, $optionView) {
            if (!is_array($obj)) {
                return $ctx->isMasterAdmin() || $ctx->canAny(['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']);
            }
            foreach ((array) ($obj['resources'] ?? []) as $resource) {
                if (is_array($resource) && $resourceView($ctx, $resource)) {
                    return true;
                }
            }
            foreach ((array) ($obj['optionLists'] ?? []) as $definition) {
                if (is_array($definition) && $optionView($ctx, $definition)) {
                    return true;
                }
            }
            return $ctx->isMasterAdmin() || $ctx->canAny(['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']);
        };
        $catalogManage = static function ($ctx, $obj) use ($resourceSubmit, $optionManage) {
            if (!is_array($obj)) {
                return $ctx->isMasterAdmin() || $ctx->canAny(['core:data.manage', 'app:tiny_tickets:data.manage']);
            }
            foreach ((array) ($obj['resources'] ?? []) as $resource) {
                if (is_array($resource) && $resourceSubmit($ctx, $resource)) {
                    return true;
                }
            }
            foreach ((array) ($obj['optionLists'] ?? []) as $definition) {
                if (is_array($definition) && $optionManage($ctx, $definition)) {
                    return true;
                }
            }
            return $ctx->isMasterAdmin() || $ctx->canAny(['core:data.manage', 'app:tiny_tickets:data.manage']);
        };
        $catalogApprove = static function ($ctx, $obj) use ($resourceApprove) {
            if (!is_array($obj) || empty($obj['resources'])) {
                return $ctx->isMasterAdmin() || $ctx->hasRole(Roles::DATA_MANAGER) || $ctx->canAny(['core:data.approve', 'app:tiny_tickets:data.approve']);
            }
            foreach ((array) $obj['resources'] as $resource) {
                if (is_array($resource) && $resourceApprove($ctx, $resource)) {
                    return true;
                }
            }
            return $ctx->isMasterAdmin() || $ctx->hasRole(Roles::DATA_MANAGER) || $ctx->canAny(['core:data.approve', 'app:tiny_tickets:data.approve']);
        };
        $dataApprover = static function ($ctx, $obj) {
            return $ctx->isMasterAdmin() || $ctx->hasRole(Roles::DATA_MANAGER) || $ctx->canAny(['core:data.approve', 'app:tiny_tickets:data.approve']);
        };
        $appCall = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            $required = array_values(array_map('strval', is_array($obj['requiredScopes'] ?? null) ? $obj['requiredScopes'] : []));
            $granted = array_values(array_map('strval', is_array($obj['grantScopes'] ?? null) ? $obj['grantScopes'] : []));
            $tokenScopes = array_values(array_map('strval', is_array($obj['tokenScopes'] ?? null) ? $obj['tokenScopes'] : []));
            $isAppToken = !empty($obj['isAppToken']);
            if ($isAppToken) {
                $actualCalling = (string) ($obj['actualCallingApp'] ?? '');
                $actualProvider = (string) ($obj['actualProviderApp'] ?? '');
                if ($actualCalling !== (string) ($obj['callingApp'] ?? '') || $actualProvider !== (string) ($obj['providerApp'] ?? '')) {
                    return AuthorizationDecisionDTO::DENIED_APP_AUDIENCE;
                }
            }
            if (array_values(array_diff($required, $granted)) !== []) {
                return AuthorizationDecisionDTO::DENIED_APP_GRANT;
            }
            if ($isAppToken && array_values(array_diff($required, $tokenScopes)) !== []) {
                return AuthorizationDecisionDTO::DENIED_APP_SCOPE;
            }
            return true;
        };
        $appTokenExchange = static function ($ctx, $obj) {
            if ($ctx->isAppToken()) {
                return AuthorizationDecisionDTO::DENIED_APP_SCOPE;
            }
            return true;
        };
        $ownerSelfToken = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            $userId = (string) ($obj['userId'] ?? '');
            if ($userId !== '' && $userId === (string) ($ctx->user?->id ?? '')) {
                return true;
            }
            return false;
        };

        return [
            'appId' => 'core',
            'objectTypes' => [
                'core_setup' => [
                    'label' => 'Core setup',
                    'allowMasterOverride' => true,
                    'operations' => ['status' => $free, 'complete' => $free],
                ],
                'core_tenant' => [
                    'label' => 'Tenant workspace',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $tenantAdmin,
                        'create' => $masterOnly,
                        'update' => $tenantAdmin,
                        'delete' => $masterOnly,
                        'export' => $tenantAdmin,
                        'clone' => $masterOnly,
                        'import' => $masterOnly,
                        'switch' => $free,
                    ],
                    'constraints' => [
                        ['operations' => ['update', 'export'], 'check' => $tenantScoped],
                        ['operations' => ['create', 'delete', 'clone', 'import'], 'check' => $masterConstraint],
                    ],
                ],
                'core_user' => [
                    'label' => 'Tenant user account',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:admin.users', 'core:delegated.users']),
                        'manage' => $cap(['core:admin.users', 'core:delegated.users']),
                        'create' => $cap(['core:admin.users', 'core:delegated.users']),
                        'update' => $cap(['core:admin.users', 'core:delegated.users']),
                        'deactivate' => $cap(['core:admin.users', 'core:delegated.users']),
                        'manage_tokens' => $cap(['core:admin.users', 'core:delegated.users']),
                        'self_tokens' => $cap([], true),
                        'manage_privileged' => $masterOnly,
                        'lookup' => $cap([
                            'app:tiny_tickets:tickets.createOnBehalf', 'app:tiny_tickets:service_requests.createOnBehalf', 'app:tiny_tickets:tickets.update',
                            'core:admin.users', 'core:delegated.users', 'core:delegated.groups', 'core:admin.groups', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:problems.viewAll',
                            'app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:assets.view',
                        ]),
                    ],
                    'constraints' => [
                        ['operations' => ['manage_privileged'], 'check' => $masterConstraint],
                        ['operations' => ['self_tokens'], 'check' => $ownerSelfToken],
                    ],
                ],
                'core_group' => [
                    'label' => 'Support group',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['app:tiny_tickets:tickets.update', 'core:admin.groups', 'core:delegated.groups', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']),
                        'manage' => $cap(['core:admin.groups', 'core:delegated.groups', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']),
                        'create' => $cap(['core:admin.groups', 'core:delegated.groups', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']),
                        'update' => $cap(['core:admin.groups', 'core:delegated.groups', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']),
                        'deactivate' => $cap(['core:admin.groups', 'core:delegated.groups', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']),
                    ],
                ],
                'core_role_assignment' => [
                    'label' => 'Role assignment',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'assign' => $cap(['core:admin.users', 'core:delegated.users']),
                        'grant_privileged' => $masterOnly,
                    ],
                    'constraints' => [
                        ['operations' => ['grant_privileged'], 'check' => $masterConstraint],
                    ],
                ],
                'core_scim' => [
                    'label' => 'SCIM 2.0 provisioning',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:scim.provision']),
                        'create' => $cap(['core:scim.provision']),
                        'update' => $cap(['core:scim.provision']),
                        'delete' => $cap(['core:scim.provision']),
                    ],
                ],
                'core_quota' => [
                    'label' => 'Tenant quotas and rate limits',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:admin.tenant', 'core:admin.users']),
                        'configure' => $cap(['core:admin.tenant']),
                    ],
                    'constraints' => [
                        ['operations' => ['read', 'configure'], 'check' => $tenantScoped],
                    ],
                ],
                'core_directory' => [
                    'label' => 'Tenant directory connection',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:admin.users', 'core:admin.auth', 'core:admin.tenant']),
                        'configure' => $cap(['core:admin.auth']),
                        'mappings_manage' => $cap(['core:admin.users', 'core:admin.tenant', 'core:admin.auth']),
                        'sync_groups' => $cap(['core:admin.users', 'core:admin.tenant', 'core:admin.auth']),
                        'lookup' => $cap([
                            'core:admin.users', 'core:admin.groups', 'app:tiny_tickets:tickets.createOnBehalf', 'app:tiny_tickets:tickets.update',
                            'app:tiny_tickets:service_requests.createOnBehalf', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:problems.viewAll',
                            'app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:assets.view',
                            'app:tiny_tickets:customers.view', 'app:tiny_tickets:customers.manage',
                        ]),
                    ],
                    'constraints' => [
                        ['operations' => ['read', 'configure', 'mappings_manage', 'sync_groups'], 'check' => $tenantScoped],
                    ],
                ],
                'core_mail_account' => [
                    'label' => 'Mail account',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:admin.mail', 'core:delegated.mail']),
                        'create' => $cap(['core:admin.mail', 'core:delegated.mail']),
                        'update' => $cap(['core:admin.mail', 'core:delegated.mail']),
                        'export' => $cap(['core:admin.mail', 'core:delegated.mail']),
                        'import' => $cap(['core:admin.mail', 'core:delegated.mail']),
                        'manage' => $cap(['core:admin.mail', 'core:delegated.mail']),
                    ],
                ],
                'core_mail_agent_setup' => [
                    'label' => 'Mail agent setup blueprint',
                    'allowMasterOverride' => true,
                    'operations' => ['read' => $cap(['core:admin.mail'])],
                ],
                'core_mail_agent' => [
                    'label' => 'Message gateway mail agent',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'view' => $cap(['core:admin.mail', 'core:admin.notifications']),
                        'operate' => $cap(['core:mail.agent']),
                        'heartbeat' => $cap(['core:mail.agent']),
                    ],
                ],
                'core_outbox' => [
                    'label' => 'Email outbox',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:admin.notifications']),
                        'retry' => $cap(['core:admin.notifications']),
                    ],
                ],
                'core_user_notification' => [
                    'label' => 'Personal notification inbox',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap([], true),
                        'mark_read' => $cap([], true),
                        'mark_all_read' => $cap([], true),
                    ],
                ],
                'core_security_audit' => [
                    'label' => 'Security and attachment audit logs',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:admin.users', 'core:admin.tenant', 'core:delegated.audit']),
                    ],
                ],
                'core_notification_settings' => [
                    'label' => 'Notification bindings',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:admin.notifications', 'core:admin.mail', 'core:admin.tenant', 'core:delegated.mail']),
                        'manage' => $cap(['core:admin.notifications', 'core:admin.mail', 'core:admin.tenant', 'core:delegated.mail']),
                    ],
                ],
                'core_webhook_subscription' => [
                    'label' => 'Webhook subscription',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $webhookAdmin,
                        'create' => $webhookAdmin,
                        'update' => $webhookAdmin,
                        'delete' => $webhookAdmin,
                        'test' => $webhookAdmin,
                    ],
                    'constraints' => [
                        ['operations' => ['read', 'create', 'update', 'delete', 'test'], 'check' => $tenantScoped],
                    ],
                ],
                'core_webhook_delivery' => [
                    'label' => 'Webhook delivery',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $webhookAdmin,
                        'retry' => $webhookAdmin,
                    ],
                    'constraints' => [
                        ['operations' => ['read', 'retry'], 'check' => $tenantScoped],
                    ],
                ],
                'core_webhook_event' => [
                    'label' => 'Domain event stream',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $webhookEventRead,
                        'replay' => $webhookAdmin,
                    ],
                    'constraints' => [
                        ['operations' => ['read', 'replay'], 'check' => $tenantScoped],
                    ],
                ],
                'core_i18n' => [
                    'label' => 'Translation catalog',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $masterOnly,
                        'update' => $masterOnly,
                    ],
                    'constraints' => [
                        ['operations' => ['read', 'update'], 'check' => $masterConstraint],
                    ],
                ],
                'core_platform' => [
                    'label' => 'Platform administration shell',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'overview' => $cap([], true),
                        'setup_access' => $cap([], true),
                        'manage_plugins' => $cap(['core:admin.tenant']),
                        'manage_directory' => $cap([], true),
                        'manage_grants' => $cap(['core:admin.tenant']),
                        'manage_credentials' => $cap(['core:admin.tenant']),
                        'manage_endpoints' => $cap(['core:admin.tenant']),
                        'main_app' => $free,
                    ],
                    'constraints' => [
                        ['operations' => ['setup_access', 'manage_directory'], 'check' => $platformSetup],
                    ],
                ],
                'core_access_grant' => [
                    'label' => 'Object access grant',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => ['permissions' => ['core:access_grants.manage']],
                        'create' => ['permissions' => ['core:access_grants.manage']],
                        'update' => ['permissions' => ['core:access_grants.manage']],
                        'delete' => ['permissions' => ['core:access_grants.manage']],
                        'replace' => ['permissions' => ['core:access_grants.manage']],
                        'manage' => ['permissions' => ['core:access_grants.manage']],
                    ],
                ],
                'core_app_grant' => [
                    'label' => 'Cross-app tenant grant',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $tenantAdmin,
                        'manage' => $tenantAdmin,
                    ],
                ],
                'core_app_credential' => [
                    'label' => 'App service credential',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $tenantAdmin,
                        'create' => $tenantAdmin,
                        'rotate' => $tenantAdmin,
                        'revoke' => $tenantAdmin,
                        'manage' => $tenantAdmin,
                        'authenticate' => $free,
                    ],
                ],
                'core_app_token' => [
                    'label' => 'Delegated app token',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'exchange' => $cap([], true),
                        'client_credentials' => $free,
                        'verify' => $free,
                    ],
                    'constraints' => [
                        ['operations' => ['exchange'], 'check' => $appTokenExchange],
                    ],
                ],
                'core_app_call' => [
                    'label' => 'Cross-app provider call',
                    'allowMasterOverride' => true,
                    'operations' => ['invoke' => $free],
                    'constraints' => [
                        ['operations' => ['invoke'], 'check' => $appCall],
                    ],
                ],
                'core_federation_peer' => [
                    'label' => 'Connected installation peer',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:federation.manage']),
                        'create' => $cap(['core:federation.manage']),
                        'update' => $cap(['core:federation.manage']),
                        'delete' => $cap(['core:federation.manage']),
                        'rotate' => $cap(['core:federation.manage']),
                        'revoke' => $cap(['core:federation.manage']),
                        'handshake' => $cap(['core:federation.manage']),
                        'call' => $cap(['core:federation.manage']),
                        'manage' => $cap(['core:federation.manage']),
                    ],
                    'constraints' => [
                        ['operations' => ['read', 'create', 'update', 'delete', 'rotate', 'revoke', 'handshake', 'call', 'manage'], 'check' => $tenantScoped],
                    ],
                ],
                'core_federation_reference' => [
                    'label' => 'Cross-install external reference',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:federation.manage']),
                        'link' => $cap(['core:federation.manage']),
                        'unlink' => $cap(['core:federation.manage']),
                        'refresh' => $cap(['core:federation.manage']),
                        'manage' => $cap(['core:federation.manage']),
                    ],
                    'constraints' => [
                        ['operations' => ['read', 'link', 'unlink', 'refresh', 'manage'], 'check' => $tenantScoped],
                    ],
                ],
                'data_admin_catalog' => [
                    'label' => 'Data administration catalog',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap([], true),
                        'manage' => $cap([], true),
                        'approve' => $cap([], true),
                    ],
                    'constraints' => [
                        ['operations' => ['read'], 'check' => $catalogRead],
                        ['operations' => ['manage'], 'check' => $catalogManage],
                        ['operations' => ['approve'], 'check' => $catalogApprove],
                    ],
                ],
                'data_admin_resource' => [
                    'label' => 'Data administration resource',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap([], true),
                        'view' => $cap([], true),
                        'submit' => $cap([], true),
                        'manage' => $cap([], true),
                        'approve' => $cap([], true),
                    ],
                    'constraints' => [
                        ['operations' => ['read', 'view'], 'check' => $resourceView],
                        ['operations' => ['manage'], 'check' => $resourceManage],
                        ['operations' => ['submit'], 'check' => $resourceSubmit],
                        ['operations' => ['approve'], 'check' => $resourceApprove],
                    ],
                ],
                'data_admin_option_list' => [
                    'label' => 'Data administration option list',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap([], true),
                        'manage' => $cap([], true),
                        'create' => $cap([], true),
                        'update' => $cap([], true),
                        'deactivate' => $cap([], true),
                    ],
                    'constraints' => [
                        ['operations' => ['read'], 'check' => $optionView],
                        ['operations' => ['manage'], 'check' => $optionManage],
                        ['operations' => ['create'], 'check' => $optionAction('create')],
                        ['operations' => ['update'], 'check' => $optionAction('update')],
                        ['operations' => ['deactivate'], 'check' => $optionAction('deactivate')],
                    ],
                ],
                'data_admin_change' => [
                    'label' => 'Data management change request',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'list' => $free,
                        'submit' => $cap(['core:data.manage', 'app:tiny_tickets:data.manage']),
                        'approve' => $cap([], true),
                        'reject' => $cap([], true),
                    ],
                    'constraints' => [
                        ['operations' => ['approve', 'reject'], 'check' => static function ($ctx, $obj) use ($dataApprover) {
                            return $dataApprover($ctx, is_array($obj) ? $obj : []);
                        }],
                    ],
                ],
                'data_admin_audit' => [
                    'label' => 'Data management audit log',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $cap(['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']),
                    ],
                ],
            ],
        ];
    }
}
