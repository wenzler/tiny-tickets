<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\AuthorizationDecisionDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Support\Roles;

/**
 * Core object authorization decision service.
 *
 * Precedence is explicit and deny-by-default: token abilities and delegated
 * app scopes are checked first, then tenant-wide capability/role grants,
 * scoped role assignments, object ACL hooks, ownership hooks and finally
 * domain constraint hooks. Master/tenant-admin overrides only apply when a
 * policy explicitly lists the override role. Domain workflow/state rules stay
 * in app constraint hooks rather than this generic service.
 */
final class AuthorizationService
{
    private const DEFAULT_SCOPE_FIELDS = [
        RoleAssignmentDTO::SCOPE_QUEUE => ['groupId', 'queueId', 'supportGroupId', 'groupIds', 'queueIds', 'supportGroupIds'],
        RoleAssignmentDTO::SCOPE_CI => ['ciId', 'ciIds', 'assetId', 'assetIds'],
        RoleAssignmentDTO::SCOPE_PROJECT => ['projectId', 'projectIds'],
        RoleAssignmentDTO::SCOPE_DRAWER => ['drawerId', 'drawerIds'],
        RoleAssignmentDTO::SCOPE_TEAM => ['teamId', 'teamIds'],
        RoleAssignmentDTO::SCOPE_ADMIN_AREA => ['adminArea', 'adminAreas'],
    ];

    public function __construct(private readonly AuthorizationPolicyRegistry $registry)
    {
    }

    public function registry(): AuthorizationPolicyRegistry
    {
        return $this->registry;
    }

    /** Effective flattened capability check (token abilities plus role permissions, any scope). */
    public function allowsCapability(AuthContextDTO $ctx, string $permission): bool
    {
        if (!$ctx->tokenAllows($permission)) {
            return false;
        }
        return in_array('*', $ctx->permissions, true) || in_array($permission, $ctx->permissions, true);
    }

    /** @param string[] $permissions */
    public function allowsAnyCapability(AuthContextDTO $ctx, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->allowsCapability($ctx, (string) $permission)) {
                return true;
            }
        }
        return false;
    }

    public function decide(
        AuthContextDTO $ctx,
        string $objectType,
        string $operation,
        mixed $objectOrId = null,
        array $context = [],
    ): AuthorizationDecisionDTO {
        $objectType = strtolower(trim($objectType));
        $operation = strtolower(trim($operation));
        $objectId = $this->objectId($objectOrId);
        $policy = $this->registry->objectType($objectType);
        if ($policy === null) {
            return new AuthorizationDecisionDTO(false, AuthorizationDecisionDTO::DENIED_UNKNOWN_OBJECT_TYPE, $objectType, $operation, $objectId);
        }
        if (!isset($policy['operations'][$operation])) {
            return new AuthorizationDecisionDTO(false, AuthorizationDecisionDTO::DENIED_UNKNOWN_OPERATION, $objectType, $operation, $objectId);
        }
        if ($this->tenantMismatch($ctx, $objectOrId, $context)) {
            return new AuthorizationDecisionDTO(false, AuthorizationDecisionDTO::DENIED_TENANT_MISMATCH, $objectType, $operation, $objectId);
        }
        $policyOp = $policy['operations'][$operation];
        if (!$this->tokenAllowsOperation($ctx, $policy, $policyOp)) {
            return new AuthorizationDecisionDTO(false, AuthorizationDecisionDTO::DENIED_TOKEN_ABILITY, $objectType, $operation, $objectId);
        }
        if ($this->appScopeDenied($ctx, $policyOp)) {
            return new AuthorizationDecisionDTO(false, AuthorizationDecisionDTO::DENIED_APP_SCOPE, $objectType, $operation, $objectId);
        }

        $allowed = false;
        $reason = AuthorizationDecisionDTO::DENIED_DEFAULT;
        if ($this->hasOverrideRole($ctx, $policyOp['overrideRoles'])) {
            $allowed = true;
            $reason = AuthorizationDecisionDTO::ALLOWED_ADMIN_OVERRIDE;
        } elseif ($this->hasTenantCapability($ctx, $policy, $operation, $policyOp)) {
            $allowed = true;
            $reason = AuthorizationDecisionDTO::ALLOWED_TENANT_CAPABILITY;
        } elseif ($this->hasScopedAssignment($ctx, $policy, $policyOp, $operation, $objectOrId, $context)) {
            $allowed = true;
            $reason = AuthorizationDecisionDTO::ALLOWED_SCOPED_ASSIGNMENT;
        } elseif (!$ctx->isActorless() && $objectOrId !== null && $this->aclGranted($ctx, $policy, $operation, $objectOrId, $context)) {
            $allowed = true;
            $reason = AuthorizationDecisionDTO::ALLOWED_ACL;
        } elseif (!$ctx->isActorless() && $objectOrId !== null && $this->ownershipGranted($ctx, $policy, $operation, $objectOrId, $context)) {
            $allowed = true;
            $reason = AuthorizationDecisionDTO::ALLOWED_OWNERSHIP;
        }

        if ($objectOrId !== null) {
            $constraintResult = $this->runConstraintHooks($ctx, $policy, $operation, $objectOrId, $context);
            if ($constraintResult !== null) {
                if (!$constraintResult['allowed']) {
                    return new AuthorizationDecisionDTO(false, $constraintResult['reason'], $objectType, $operation, $objectId);
                }
                if (!$allowed) {
                    $allowed = true;
                    $reason = AuthorizationDecisionDTO::ALLOWED_DOMAIN_CONSTRAINT;
                }
            }
        }
        return new AuthorizationDecisionDTO($allowed, $reason, $objectType, $operation, $objectId);
    }

    public function hasObjectType(string $objectType): bool
    {
        return $this->registry->hasObjectType(strtolower(trim($objectType)));
    }

    public function can(
        AuthContextDTO $ctx,
        string $objectType,
        string $operation,
        mixed $objectOrId = null,
        array $context = [],
    ): bool {
        return $this->decide($ctx, $objectType, $operation, $objectOrId, $context)->allowed;
    }

    /** @return array<string, bool> */
    public function accessMap(
        AuthContextDTO $ctx,
        string $objectType,
        mixed $objectOrId = null,
        ?array $operations = null,
        array $context = [],
    ): array {
        $out = [];
        foreach ($this->decisionMap($ctx, $objectType, $objectOrId, $operations, $context) as $operation => $decision) {
            $out[$operation] = $decision['allowed'];
        }
        return $out;
    }

    /** @return array<string, array{allowed:bool,reason:string}> */
    public function decisionMap(
        AuthContextDTO $ctx,
        string $objectType,
        mixed $objectOrId = null,
        ?array $operations = null,
        array $context = [],
    ): array {
        $type = strtolower(trim($objectType));
        $policy = $this->registry->objectType($type);
        $names = $operations;
        if ($names === null) {
            $names = $policy === null ? [] : array_keys($policy['operations']);
        }
        $out = [];
        foreach ($names as $operation) {
            $decision = $this->decide($ctx, $type, (string) $operation, $objectOrId, $context);
            $out[(string) $operation] = ['allowed' => $decision->allowed, 'reason' => $decision->reason];
        }
        return $out;
    }

    public function isVisible(
        AuthContextDTO $ctx,
        string $objectType,
        mixed $objectOrId,
        string $operation = 'read',
        array $context = [],
    ): bool {
        if (!$this->decide($ctx, $objectType, $operation, $objectOrId, $context)->allowed) {
            return false;
        }
        $policy = $this->registry->objectType($objectType);
        if ($policy === null) {
            return false;
        }
        foreach ($policy['visibilityHooks'] as $hook) {
            if ($hook($ctx, $objectOrId, $context) === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Return only accessible objects. The input keys are not relied on; the
     * result is a list of visible objects. Hidden objects never leak.
     *
     * @param iterable<mixed> $objects
     * @return array<int, mixed>
     */
    public function filterVisible(
        AuthContextDTO $ctx,
        string $objectType,
        iterable $objects,
        string $operation = 'read',
        array $context = [],
    ): array {
        $out = [];
        foreach ($objects as $object) {
            if ($this->isVisible($ctx, $objectType, $object, $operation, $context)) {
                $out[] = $object;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function catalog(AuthContextDTO $ctx): array
    {
        $catalog = $this->registry->catalogMetadata();
        $capabilities = [];
        foreach ($catalog['objectTypes'] as $type => $policy) {
            foreach ($policy['operations'] as $operation) {
                $capabilities[$type][$operation] = $this->decide($ctx, $type, $operation, null)->allowed;
            }
        }
        $permissions = array_values(array_unique(array_map('strval', $ctx->permissions)));
        sort($permissions);
        $catalog['actor'] = [
            'id' => $ctx->actorId(),
            'type' => $ctx->actorKind(),
            'actorless' => $ctx->isActorless(),
            'roles' => $ctx->user !== null ? array_values($ctx->user->roles) : [],
            'permissions' => $permissions,
            'tokenRestricted' => $ctx->tokenAbilities !== null,
            'delegatedApp' => $ctx->callingApp,
            'appScopes' => $ctx->appScopes,
            'credentialId' => $ctx->credentialId,
            'capabilities' => $capabilities,
        ];
        return $catalog;
    }

    /** @return array{allowed:bool,reason:string}|null */
    private function runConstraintHooks(
        AuthContextDTO $ctx,
        array $policy,
        string $operation,
        mixed $objectOrId,
        array $context,
    ): ?array {
        $allowed = false;
        foreach ($policy['constraintHooks'] as $hook) {
            if (!$this->hookMatches($hook, $operation)) {
                continue;
            }
            $result = ($hook['callback'])($ctx, $objectOrId, $operation, $context);
            if ($result === null) {
                continue;
            }
            if ($result === true) {
                $allowed = true;
                continue;
            }
            if ($result === false) {
                return ['allowed' => false, 'reason' => AuthorizationDecisionDTO::DENIED_DOMAIN_CONSTRAINT];
            }
            if (is_string($result)) {
                $reason = trim($result);
                if (preg_match('/^[a-z][a-z0-9_.-]{1,127}$/', $reason) !== 1) {
                    $reason = AuthorizationDecisionDTO::DENIED_DOMAIN_CONSTRAINT;
                }
                return ['allowed' => false, 'reason' => $reason];
            }
            if (is_array($result)) {
                $ok = !empty($result['allowed']);
                if ($ok) {
                    $allowed = true;
                    continue;
                }
                $reason = isset($result['reason']) && is_string($result['reason']) && preg_match('/^[a-z][a-z0-9_.-]{1,127}$/', $result['reason']) === 1
                    ? $result['reason']
                    : AuthorizationDecisionDTO::DENIED_DOMAIN_CONSTRAINT;
                return ['allowed' => false, 'reason' => $reason];
            }
            return ['allowed' => false, 'reason' => AuthorizationDecisionDTO::DENIED_DOMAIN_CONSTRAINT];
        }
        return $allowed ? ['allowed' => true, 'reason' => AuthorizationDecisionDTO::ALLOWED_DOMAIN_CONSTRAINT] : null;
    }

    private function aclGranted(AuthContextDTO $ctx, array $policy, string $operation, mixed $objectOrId, array $context): bool
    {
        foreach ($policy['aclHooks'] as $hook) {
            if (!$this->hookMatches($hook, $operation)) {
                continue;
            }
            if (($hook['callback'])($ctx, $objectOrId, $operation, $context) === true) {
                return true;
            }
        }
        return false;
    }

    private function ownershipGranted(AuthContextDTO $ctx, array $policy, string $operation, mixed $objectOrId, array $context): bool
    {
        foreach ($policy['ownershipHooks'] as $hook) {
            if (!$this->hookMatches($hook, $operation)) {
                continue;
            }
            if (($hook['callback'])($ctx, $objectOrId, $operation, $context) === true) {
                return true;
            }
        }
        return false;
    }

    private function hookMatches(array $hook, string $operation): bool
    {
        $ops = $hook['operations'] ?? [];
        return in_array('*', $ops, true) || in_array($operation, $ops, true);
    }

    private function tokenAllowsOperation(AuthContextDTO $ctx, array $policy, array $policyOp): bool
    {
        if (!empty($policyOp['skipTokenCheck'])) {
            return true;
        }
        if ($ctx->tokenAbilities === null) {
            return true;
        }
        if (in_array('*', $ctx->tokenAbilities, true)) {
            return true;
        }
        $permissions = $policyOp['permissions'];
        if ($permissions !== []) {
            foreach ($permissions as $permission) {
                if ($ctx->tokenAllows($permission)) {
                    return true;
                }
            }
            return false;
        }
        foreach ($policy['roleGrants'] as $roleId => $ops) {
            if (!in_array($policyOp['name'], $ops, true)) {
                continue;
            }
            foreach ($this->registry->permissionsForRole($roleId) as $permission) {
                if ($ctx->tokenAllows($permission)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function appScopeDenied(AuthContextDTO $ctx, array $policyOp): bool
    {
        $required = $policyOp['appScopes'];
        if ($required === [] || !$ctx->isAppToken()) {
            return false;
        }
        $scopes = $ctx->appScopes ?? [];
        if (in_array('*', $scopes, true)) {
            return false;
        }
        return array_intersect($required, $scopes) === [];
    }

    private function tenantMismatch(AuthContextDTO $ctx, mixed $objectOrId, array $context): bool
    {
        $contextTenant = isset($context['tenantId']) && is_scalar($context['tenantId']) ? trim((string) $context['tenantId']) : '';
        if ($contextTenant !== '' && $contextTenant !== $ctx->tenant->id) {
            return true;
        }
        $tenantId = $this->objectValue($objectOrId, 'tenantId');
        if ($tenantId === null) {
            $tenantId = $this->objectValue($objectOrId, 'tenant_id');
        }
        if (is_scalar($tenantId) && trim((string) $tenantId) !== '' && (string) $tenantId !== $ctx->tenant->id) {
            return true;
        }
        return false;
    }

    private function hasOverrideRole(AuthContextDTO $ctx, array $overrideRoles): bool
    {
        if ($overrideRoles === []) {
            return false;
        }
        foreach ($overrideRoles as $roleId) {
            if ($roleId === Roles::MASTER && $ctx->isMasterAdmin()) {
                return true;
            }
            foreach (($ctx->user?->assignments ?? []) as $assignment) {
                if ($assignment->role !== $roleId) {
                    continue;
                }
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS) {
                    return true;
                }
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT
                    && ($assignment->scopeId === null || $assignment->scopeId === '' || $assignment->scopeId === $ctx->tenant->id)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function hasTenantCapability(AuthContextDTO $ctx, array $policy, string $operation, array $policyOp): bool
    {
        if (!empty($policyOp['capabilityOnly'])) {
            foreach ($policyOp['permissions'] as $permission) {
                if ($this->allowsCapability($ctx, $permission)) {
                    return true;
                }
            }
            return false;
        }
        $tenantPermissions = $policyOp['tenantPermissions'] ?? null;
        $permissions = is_array($tenantPermissions) ? $tenantPermissions : $policyOp['permissions'];
        foreach ($permissions as $permission) {
            if (!$ctx->tokenAllows($permission)) {
                continue;
            }
            foreach (($ctx->user?->assignments ?? []) as $assignment) {
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS && $ctx->roleAllows($assignment->role, $permission)) {
                    return true;
                }
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT
                    && ($assignment->scopeId === null || $assignment->scopeId === '' || $assignment->scopeId === $ctx->tenant->id)
                    && $ctx->roleAllows($assignment->role, $permission)) {
                    return true;
                }
            }
        }
        foreach ($policy['roleGrants'] as $roleId => $ops) {
            if (!in_array($operation, $ops, true)) {
                continue;
            }
            foreach (($ctx->user?->assignments ?? []) as $assignment) {
                if ($assignment->role !== $roleId) {
                    continue;
                }
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS) {
                    return true;
                }
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT
                    && ($assignment->scopeId === null || $assignment->scopeId === '' || $assignment->scopeId === $ctx->tenant->id)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function hasScopedAssignment(
        AuthContextDTO $ctx,
        array $policy,
        array $policyOp,
        string $operation,
        mixed $objectOrId,
        array $context,
    ): bool {
        $scopeTypes = $policyOp['scopeTypes'];
        if ($scopeTypes === []) {
            return false;
        }
        foreach (($ctx->user?->assignments ?? []) as $assignment) {
            $scopeType = $assignment->scopeType;
            if (in_array($scopeType, [RoleAssignmentDTO::SCOPE_TENANT, RoleAssignmentDTO::SCOPE_GLOBAL, RoleAssignmentDTO::SCOPE_PLATFORM, RoleAssignmentDTO::SCOPE_ALL_TENANTS], true)) {
                continue;
            }
            if (!in_array($scopeType, $scopeTypes, true) || $assignment->scopeId === null || $assignment->scopeId === '') {
                continue;
            }
            $roleGrants = in_array($operation, $policy['roleGrants'][$assignment->role] ?? [], true);
            $permissionGrants = false;
            foreach ($policyOp['permissions'] as $permission) {
                if ($ctx->tokenAllows($permission) && $ctx->roleAllows($assignment->role, $permission)) {
                    $permissionGrants = true;
                    break;
                }
            }
            if (!$roleGrants && !$permissionGrants) {
                continue;
            }
            $scopeIds = $this->scopeIdsFor($scopeType, $objectOrId, $context, $policyOp['scopeFields']);
            if (in_array($assignment->scopeId, $scopeIds, true)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, string[]> $scopeFields @return string[] */
    private function scopeIdsFor(string $scopeType, mixed $objectOrId, array $context, array $scopeFields): array
    {
        $ids = [];
        if (isset($context['scopeIds']) && is_array($context['scopeIds'])) {
            $value = $context['scopeIds'][$scopeType] ?? null;
            $ids = array_merge($ids, $this->idList($value));
        }
        if (isset($context['scopeType'], $context['scopeId']) && (string) $context['scopeType'] === $scopeType) {
            $ids = array_merge($ids, $this->idList($context['scopeId']));
        }
        $fields = $scopeFields[$scopeType] ?? self::DEFAULT_SCOPE_FIELDS[$scopeType] ?? [];
        foreach ($fields as $field) {
            $ids = array_merge($ids, $this->idList($this->objectValue($objectOrId, $field)));
        }
        return array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
    }

    /** @return string[] */
    private function idList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        $values = is_array($value) ? $value : [$value];
        $out = [];
        foreach ($values as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $out[] = trim((string) $item);
            }
        }
        return $out;
    }

    private function objectId(mixed $objectOrId): ?string
    {
        if (is_scalar($objectOrId)) {
            $text = trim((string) $objectOrId);
            return $text === '' ? null : $text;
        }
        $id = $this->objectValue($objectOrId, 'id');
        return is_scalar($id) && trim((string) $id) !== '' ? trim((string) $id) : null;
    }

    private function objectValue(mixed $objectOrId, string $field): mixed
    {
        if (is_array($objectOrId)) {
            return $objectOrId[$field] ?? null;
        }
        if (is_object($objectOrId)) {
            if (isset($objectOrId->{$field})) {
                return $objectOrId->{$field};
            }
            if (method_exists($objectOrId, $field)) {
                return $objectOrId->{$field}();
            }
            if (method_exists($objectOrId, 'get' . ucfirst($field))) {
                return $objectOrId->{'get' . ucfirst($field)}();
            }
            $vars = get_object_vars($objectOrId);
            return $vars[$field] ?? null;
        }
        return null;
    }
}
