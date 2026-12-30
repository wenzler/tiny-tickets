<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\DrawerNodeDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * Doc Drawer role checks combining tenant-wide permissions, drawer-scoped role
 * assignments (Users page), per-drawer ACL entries and node-level restrict-only
 * allowlists for folders, pages and files.
 */
final class DrawerAccessService
{
    public function __construct(
        private readonly ?DrawerRepositoryInterface $drawers = null,
        private readonly ?UserRepositoryInterface $users = null,
        private readonly ?ItsmConfig $config = null,
        private readonly ?ApprovalPolicyService $approvalPolicy = null,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return array<string, string[]> */
    public function roleGrants(): array
    {
        return DrawerPolicies::roleOperationGrants();
    }

    /** @return array<string, string[]> */
    public function rolePermissionMap(): array
    {
        $map = [];
        if ($this->config !== null) {
            foreach ($this->config->roleIds() as $roleId) {
                $map[$roleId] = $this->config->permissionsForRole($roleId);
            }
        }
        foreach ($this->rolePermissions() as $role => $permissions) {
            $map[$role] = array_values(array_unique(array_merge($map[$role] ?? [], $permissions)));
        }
        return $map;
    }

    public function rolePermissions(): array
    {
        $out = [];
        foreach ($this->roleGrants() as $role => $operations) {
            $permissions = [];
            foreach (DrawerPolicies::CORE_OPERATIONS as $operation) {
                if (in_array($operation, $operations, true)) {
                    $permissions[] = DrawerPolicies::operationPermission($operation);
                }
            }
            $out[$role] = array_values(array_unique(array_filter($permissions)));
        }
        return $out;
    }

    /** @return string[] */
    public function roleShortPermissions(string $role): array
    {
        $operations = $this->roleGrants()[$role] ?? [];
        return array_values(array_intersect(DrawerPolicies::CORE_OPERATIONS, is_array($operations) ? $operations : []));
    }

    /** @return string[] */
    public function roleOperations(string $role): array
    {
        $operations = $this->roleGrants()[$role] ?? [];
        return array_values(is_array($operations) ? $operations : []);
    }

    /** @return array<string, bool> */
    private function validateCore(AuthContextDTO $ctx, string $objectType, array $object, array $core): array
    {
        unset($object, $objectType);
        $out = [];
        foreach (DrawerPolicies::CORE_OPERATION_PERMISSIONS as $operation => $permission) {
            $out[$operation] = (bool) ($core[$operation] ?? false) && $ctx->tokenAllows($permission);
        }
        return $out;
    }

    /** @param array<string, bool> $core */
    private function operationMapFromCore(array $core, bool $archived = false): array
    {
        $writable = !$archived;
        $canEdit = (bool) ($core['edit'] ?? false);
        $canReview = (bool) ($core['review'] ?? false);
        $canPublish = (bool) ($core['publish'] ?? false);
        $canManage = (bool) ($core['manage'] ?? false);
        $canView = (bool) ($core['view'] ?? false);
        $approve = $canPublish || $canManage;
        return [
            'view' => $canView && (!$archived || $canManage),
            'edit' => $canEdit && $writable,
            'review' => $canReview,
            'publish' => $canPublish && $writable,
            'manage' => $canManage,
            'comment' => $canView && $writable,
            'resolve' => ($canEdit || $canReview || $canManage) && $writable,
            'upload' => $canEdit && $writable,
            'download' => $canView,
            'create' => $canEdit && $writable,
            'withdraw' => $canEdit && $writable,
            'approve' => $approve && $writable,
            'reject' => ($canReview || $canManage) && $writable,
            'archive' => $canManage,
            'restore' => $canManage,
            'manage_access' => $canManage,
            'template_manage' => $canManage,
            'connector_manage' => $canManage,
            'connector_invoke' => $canView && $writable,
            'manifest_create' => $approve && $writable,
            'manifest_sign' => $approve && $writable,
            'manifest_revoke' => $approve && $writable,
            'manifest_verify' => $canView,
            'sign' => $approve && $writable,
            'revoke' => $approve && $writable,
            'verify' => $canView,
            'view_restricted' => $canView,
        ];
    }

    /** @param array<string, bool> $operations */
    private function decideOperations(AuthContextDTO $ctx, string $objectType, array $object, array $operations): array
    {
        unset($ctx, $object);
        $allowed = match ($objectType) {
            'drawer' => DrawerPolicies::DRAWER_OPERATIONS,
            'drawer_revision' => ['view', 'create', 'withdraw', 'approve', 'reject', 'publish'],
            'drawer_comment' => ['view', 'comment', 'resolve', 'delete'],
            'drawer_manifest' => ['view', 'manifest_create', 'manifest_sign', 'manifest_revoke', 'manifest_verify', 'sign', 'revoke', 'verify', 'download'],
            'drawer_connector' => ['view', 'manage', 'connector_invoke'],
            default => DrawerPolicies::NODE_OPERATIONS,
        };
        $out = [];
        foreach ($allowed as $operation) {
            $out[$operation] = (bool) ($operations[$operation] ?? false);
        }
        return $out;
    }

    /** @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool} */
    public function drawerOperationMap(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        $raw = $this->permissionsForUser($ctx->user, $drawer, $this->rolePermissionMap(), $ctx->tokenAbilities, true);
        $core = $this->validateCore($ctx, 'drawer', DrawerPolicies::drawerObject($drawer), $raw);
        $operations = $this->operationMapFromCore($core, $drawer->archived);
        return $this->decideOperations($ctx, 'drawer', DrawerPolicies::drawerObject($drawer), $operations);
    }

    /** @return array<string, bool> */
    public function drawerAccessMap(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        $operations = $this->drawerOperationMap($ctx, $drawer);
        $out = [];
        foreach (DrawerPolicies::DRAWER_OPERATIONS as $operation) {
            if (in_array($operation, ['manage_drawers', 'edit_any'], true)) {
                continue;
            }
            $out[$operation] = (bool) ($operations[$operation] ?? false);
        }
        return $out;
    }

    public function canDrawerOperation(AuthContextDTO $ctx, DrawerDTO $drawer, string $operation): bool
    {
        return (bool) ($this->drawerOperationMap($ctx, $drawer)[$operation] ?? false);
    }

    private function hasTenantCapability(AuthContextDTO $ctx, string $permission): bool
    {
        if (!$ctx->tokenAllows($permission)) {
            return false;
        }
        if ($ctx->isMasterAdmin()) {
            return true;
        }
        if ($ctx->user?->hasRole(Roles::TENANT_ADMIN) === true) {
            return true;
        }
        return $ctx->tenantCan($permission);
    }

    public function canManageDrawers(AuthContextDTO $ctx): bool
    {
        return $this->hasTenantCapability($ctx, 'app:doc_drawer:drawer.manage');
    }

    public function canEditAnyDrawer(AuthContextDTO $ctx): bool
    {
        return $this->hasTenantCapability($ctx, 'app:doc_drawer:drawer.edit')
            || $this->hasTenantCapability($ctx, 'app:doc_drawer:drawer.manage');
    }

    /** @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool} */
    public function drawerPermissions(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        $raw = $this->permissionsForUser($ctx->user, $drawer, $this->rolePermissionMap(), $ctx->tokenAbilities, true);
        return $this->validateCore($ctx, 'drawer', DrawerPolicies::drawerObject($drawer), $raw);
    }

    /** @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool} */
    public function drawerRolePermissions(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        $raw = $this->permissionsForUser($ctx->user, $drawer, $this->rolePermissionMap(), $ctx->tokenAbilities, false);
        return $this->validateCore($ctx, 'drawer', DrawerPolicies::drawerObject($drawer), $raw);
    }

    /**
     * Resolve effective drawer-level permissions for one user without needing a
     * request context (used by effective-access previews and node ACL ceilings).
     *
     * @param array<string, string[]> $rolePermissionsByRole
     * @param string[]|null $tokenAbilities
     * @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool}
     */
    public function permissionsForUser(
        UserDTO $user,
        DrawerDTO $drawer,
        array $rolePermissionsByRole,
        ?array $tokenAbilities = null,
        bool $includeTenantVisibility = true,
    ): array {
        $perms = array_fill_keys(array_keys(DrawerPolicies::CORE_OPERATION_PERMISSIONS), false);
        $roleAllows = static function (string $role, string $permission) use ($rolePermissionsByRole): bool {
            $list = $rolePermissionsByRole[$role] ?? [];
            return in_array('*', $list, true) || in_array($permission, $list, true);
        };
        $isMaster = $user->hasRole(Roles::MASTER) || $user->hasRole(Roles::TENANT_ADMIN);
        foreach (DrawerPolicies::CORE_OPERATION_PERMISSIONS as $key => $permission) {
            if ($tokenAbilities !== null && !in_array('*', $tokenAbilities, true) && !in_array($permission, $tokenAbilities, true)) {
                continue;
            }
            $allowed = $isMaster;
            if (!$allowed) {
                foreach ($user->assignments as $assignment) {
                    if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT && $roleAllows($assignment->role, $permission)) {
                        $allowed = true;
                        break;
                    }
                    if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_DRAWER && $assignment->scopeId === $drawer->id && $roleAllows($assignment->role, $permission)) {
                        $allowed = true;
                        break;
                    }
                    if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TEAM && $drawer->teamId !== null && $drawer->teamId !== '' && $assignment->scopeId === $drawer->teamId && $roleAllows($assignment->role, $permission)) {
                        $allowed = true;
                        break;
                    }
                }
            }
            if (!$allowed) {
                foreach ($drawer->access as $entry) {
                    $role = (string) ($entry['role'] ?? '');
                    if (in_array($key, $this->roleShortPermissions($role), true) && $this->principalMatchesUser($user, $entry)) {
                        $allowed = true;
                        break;
                    }
                }
            }
            $perms[$key] = $allowed;
        }
        if ($drawer->teamId !== null && $drawer->teamId !== '' && in_array($drawer->teamId, $user->groupIds, true)) {
            $perms['view'] = true;
        }
        if ($includeTenantVisibility && $drawer->visibility === 'tenant') {
            $perms['view'] = true;
        }
        return $perms;
    }

    /**
     * Drawer-level permissions for an ACL principal (used as the ceiling for
     * restrict-only node overrides).
     *
     * @param array<string, string[]> $rolePermissionsByRole
     * @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool}
     */
    public function permissionsForPrincipal(
        DrawerDTO $drawer,
        string $principalType,
        string $principalId,
        ?UserDTO $user,
        array $rolePermissionsByRole,
    ): array {
        if ($principalType === 'user' && $user !== null) {
            return $this->permissionsForUser($user, $drawer, $rolePermissionsByRole, null, true);
        }
        $perms = array_fill_keys(array_keys(DrawerPolicies::CORE_OPERATION_PERMISSIONS), false);
        foreach ($drawer->access as $entry) {
            if (!$this->principalMatchesPrincipal($principalType, $principalId, $entry)) {
                continue;
            }
            foreach ($this->roleShortPermissions((string) ($entry['role'] ?? '')) as $key) {
                $perms[$key] = true;
            }
        }
        if ($drawer->visibility === 'tenant') {
            $perms['view'] = true;
        }
        return $perms;
    }

    /**
     * Resolve effective node permissions by intersecting drawer-level
     * permissions with every inherited restrict-only allowlist. A node with
     * inheritAccess=false breaks parent node restrictions but remains bounded
     * by the drawer-level permission ceiling.
     *
     * @param DrawerNodeDTO[] $nodes
     * @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool}
     */
    public function nodePermissions(AuthContextDTO $ctx, DrawerDTO $drawer, array $nodes, DrawerNodeDTO $node): array
    {
        $base = $this->drawerPermissions($ctx, $drawer);
        $restrictedAllowed = $this->canViewRestricted($ctx, $drawer->id);
        $raw = $this->resolveNodePermissions(
            $base,
            $restrictedAllowed,
            $nodes,
            $node,
            fn (array $entry): bool => $this->principalMatches($ctx, $entry)
        );
        $type = DrawerPolicies::nodeObjectType($node->type);
        return $this->validateCore($ctx, $type, DrawerPolicies::nodeObject($node, $drawer), $raw);
    }

    /** @return array<string, bool> */
    public function nodeOperationMap(AuthContextDTO $ctx, DrawerDTO $drawer, array $nodes, DrawerNodeDTO $node): array
    {
        $core = $this->nodePermissions($ctx, $drawer, $nodes, $node);
        $operations = $this->operationMapFromCore($core, $drawer->archived);
        $type = DrawerPolicies::nodeObjectType($node->type);
        return $this->decideOperations($ctx, $type, DrawerPolicies::nodeObject($node, $drawer), $operations);
    }

    /** @return array<string, bool> */
    public function nodeAccessMap(AuthContextDTO $ctx, DrawerDTO $drawer, array $nodes, DrawerNodeDTO $node): array
    {
        $operations = $this->nodeOperationMap($ctx, $drawer, $nodes, $node);
        $out = [];
        foreach (DrawerPolicies::NODE_OPERATIONS as $operation) {
            $out[$operation] = (bool) ($operations[$operation] ?? false);
        }
        return $out;
    }

    public function canNodeOperation(AuthContextDTO $ctx, DrawerDTO $drawer, array $nodes, DrawerNodeDTO $node, string $operation): bool
    {
        return (bool) ($this->nodeOperationMap($ctx, $drawer, $nodes, $node)[$operation] ?? false);
    }

    public function canManageConnectors(AuthContextDTO $ctx): bool
    {
        return $this->hasTenantCapability($ctx, 'app:doc_drawer:drawer.manage');
    }

    public function canUseConnectors(AuthContextDTO $ctx): bool
    {
        if (!$ctx->tokenAllows('app:doc_drawer:drawer.view')) {
            return false;
        }
        if ($ctx->isMasterAdmin() || $ctx->user?->hasRole(Roles::TENANT_ADMIN) === true) {
            return true;
        }
        if ($this->hasDirectDrawerRole($ctx)) {
            return true;
        }
        foreach (($this->drawers?->drawersForTenant($ctx->tenant->id) ?? []) as $drawer) {
            if ($this->canView($ctx, $drawer)) {
                return true;
            }
        }
        return false;
    }

    private function hasDirectDrawerRole(AuthContextDTO $ctx): bool
    {
        $roles = $this->roleGrants();
        foreach (($ctx->user?->assignments ?? []) as $assignment) {
            if (isset($roles[$assignment->role])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Drawer ACL rows projected as coarse AppModel capability assignments.
     * Drawer/node row scope remains enforced by DrawerAccessService.
     *
     * @return array<int, array{principalId:string,principalKind:string,roleId:string,scopeType:string,scopeId:?string,tenantId:string,id:string}>
     */
    public function capabilityAssignmentsForUser(string $tenantId, UserDTO $user): array
    {
        $roles = $this->roleGrants();
        $out = [];
        foreach (($this->drawers?->drawersForTenant($tenantId) ?? []) as $drawer) {
            if ($drawer->tenantId !== $tenantId) {
                continue;
            }
            foreach ($drawer->access as $entry) {
                if (!is_array($entry) || !$this->principalMatchesUser($user, $entry)) {
                    continue;
                }
                $role = (string) ($entry['role'] ?? '');
                if (!isset($roles[$role])) {
                    continue;
                }
                $key = $drawer->id . ':' . $role;
                if (isset($out[$key])) {
                    continue;
                }
                $out[$key] = [
                    'principalId' => $user->id,
                    'principalKind' => 'user',
                    'roleId' => $role,
                    'scopeType' => 'tenant',
                    'scopeId' => null,
                    'tenantId' => $tenantId,
                    'id' => 'drawer-acl:' . $drawer->id . ':' . $user->id . ':' . $role,
                ];
            }
        }
        return array_values($out);
    }

    /**
     * Resolve effective node permissions for a specific user (effective access
     * preview).
     *
     * @param DrawerNodeDTO[] $nodes
     * @param array<string, string[]> $rolePermissionsByRole
     * @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool}
     */
    public function nodePermissionsForUser(
        UserDTO $user,
        DrawerDTO $drawer,
        array $nodes,
        DrawerNodeDTO $node,
        array $rolePermissionsByRole,
    ): array {
        $base = $this->permissionsForUser($user, $drawer, $rolePermissionsByRole, null, true);
        $roleBase = $this->permissionsForUser($user, $drawer, $rolePermissionsByRole, null, false);
        return $this->resolveNodePermissions(
            $base,
            $roleBase['view'],
            $nodes,
            $node,
            fn (array $entry): bool => $this->principalMatchesUser($user, $entry)
        );
    }

    /**
     * @param DrawerNodeDTO[] $nodes
     * @param array{view:bool,edit:bool,review:bool,publish:bool,manage:bool} $base
     * @param callable(array<string, mixed>): bool $matches
     * @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool}
     */
    private function resolveNodePermissions(array $base, bool $restrictedAllowed, array $nodes, DrawerNodeDTO $node, callable $matches): array
    {
        $byId = [];
        foreach ($nodes as $candidate) {
            $byId[$candidate->id] = $candidate;
        }
        $chain = [];
        $cursor = $node;
        $guard = 0;
        while ($cursor !== null && $guard++ < 100) {
            $chain[] = $cursor;
            $cursor = $cursor->parentId !== null ? ($byId[$cursor->parentId] ?? null) : null;
        }
        $chain = array_reverse($chain);
        $effective = $base;
        $restrictedBlocked = false;
        foreach ($chain as $step) {
            if (!$step->inheritAccess) {
                $effective = $base;
                $restrictedBlocked = false;
            }
            if ($step->restricted && !$restrictedAllowed) {
                $restrictedBlocked = true;
            }
            if ($step->access !== []) {
                $allowed = array_fill_keys(array_keys(DrawerPolicies::CORE_OPERATION_PERMISSIONS), false);
                foreach ($step->access as $entry) {
                    if (!$matches($entry)) {
                        continue;
                    }
                    foreach ($this->roleShortPermissions((string) ($entry['role'] ?? '')) as $key) {
                        $allowed[$key] = true;
                    }
                }
                foreach ($effective as $key => $value) {
                    $effective[$key] = $value && $allowed[$key];
                }
            }
        }
        if ($restrictedBlocked) {
            return array_fill_keys(array_keys(DrawerPolicies::CORE_OPERATION_PERMISSIONS), false);
        }
        return $effective;
    }

    public function canManage(AuthContextDTO $ctx, string $drawerId): bool
    {
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->drawerPermissions($ctx, $drawer)['manage'];
    }

    public function canEdit(AuthContextDTO $ctx, string $drawerId): bool
    {
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->drawerPermissions($ctx, $drawer)['edit'];
    }

    public function canReview(AuthContextDTO $ctx, string $drawerId): bool
    {
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->drawerPermissions($ctx, $drawer)['review'];
    }

    public function canPublish(AuthContextDTO $ctx, string $drawerId): bool
    {
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->drawerPermissions($ctx, $drawer)['publish'];
    }

    public function canViewRestricted(AuthContextDTO $ctx, string $drawerId): bool
    {
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->drawerRolePermissions($ctx, $drawer)['view'];
    }

    /** @return string[] */
    public function drawerRolesForContext(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        $roles = [];
        $grants = $this->roleGrants();
        foreach (($ctx->user?->assignments ?? []) as $assignment) {
            $role = $assignment->role;
            if (!isset($grants[$role])) {
                continue;
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT
                || $assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS
                || ($assignment->scopeType === RoleAssignmentDTO::SCOPE_DRAWER && $assignment->scopeId === $drawer->id)
                || ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TEAM && $drawer->teamId !== null && $drawer->teamId !== '' && $assignment->scopeId === $drawer->teamId)) {
                $roles[$role] = true;
            }
        }
        if ($ctx->user !== null) {
            foreach ($drawer->access as $entry) {
                $role = (string) ($entry['role'] ?? '');
                if (isset($grants[$role]) && $this->principalMatchesUser($ctx->user, $entry)) {
                    $roles[$role] = true;
                }
            }
        }
        return array_keys($roles);
    }

    public function canView(AuthContextDTO $ctx, DrawerDTO $drawer): bool
    {
        if ($drawer->archived && !$this->canManage($ctx, $drawer->id)) {
            return false;
        }
        return $this->drawerPermissions($ctx, $drawer)['view'];
    }

    /** True when the actor created the drawer (its owner). */
    public function isOwner(AuthContextDTO $ctx, DrawerDTO $drawer): bool
    {
        return $ctx->user->id !== '' && $drawer->createdBy === $ctx->user->id;
    }

    /**
     * True when the actor owns the drawer or is explicitly a member through a
     * drawer ACL entry (user, support group or directory group) or a
     * drawer-scoped role assignment. Tenant-wide read visibility alone does not
     * make a user a member.
     */
    public function isMember(AuthContextDTO $ctx, DrawerDTO $drawer): bool
    {
        if ($this->isOwner($ctx, $drawer)) {
            return true;
        }
        foreach ($ctx->user->assignments as $assignment) {
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_DRAWER && $assignment->scopeId === $drawer->id) {
                return true;
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TEAM && $drawer->teamId !== null && $drawer->teamId !== '' && $assignment->scopeId === $drawer->teamId) {
                return true;
            }
        }
        if ($drawer->teamId !== null && $drawer->teamId !== '' && in_array($drawer->teamId, $ctx->user->groupIds, true)) {
            return true;
        }
        foreach ($drawer->access as $entry) {
            if ($this->principalMatchesUser($ctx->user, $entry)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Evaluate whether the actor may approve the given revision.
     * Normal content: publisher or drawer admin; restricted content: drawer
     * admin (or higher tenant-wide admin). Self-approval follows the tenant
     * approval policy (four-eyes when a peer exists, audited sole-approver
     * self-approval otherwise, always blocked when strict four-eyes is on).
     *
     * @param DrawerNodeDTO[] $nodes
     * @return array{authorized:bool,self:bool,allowed:bool,blocked:bool,soleApprover:bool,strict:bool,peerCount:int}
     */
    public function approvalVerdict(
        AuthContextDTO $ctx,
        DrawerDTO $drawer,
        array $nodes,
        DrawerNodeDTO $node,
        string $authorId,
    ): array {
        $isSelf = $ctx->user->id === $authorId;
        $strict = (bool) ($ctx->tenant->strictFourEyes ?? false);
        $drawerPerms = $this->drawerPermissions($ctx, $drawer);
        $nodePerms = $this->nodePermissions($ctx, $drawer, $nodes, $node);
        $nodeAllowed = $nodePerms['publish'] || $nodePerms['manage'];
        $authorized = $nodeAllowed && ($node->restricted
            ? $drawerPerms['manage']
            : ($drawerPerms['manage'] || $drawerPerms['publish']));
        if (!$authorized) {
            return [
                'authorized' => false,
                'self' => $isSelf,
                'allowed' => false,
                'blocked' => false,
                'soleApprover' => false,
                'strict' => $strict,
                'peerCount' => 0,
            ];
        }
        if (!$isSelf) {
            return [
                'authorized' => true,
                'self' => false,
                'allowed' => true,
                'blocked' => false,
                'soleApprover' => false,
                'strict' => $strict,
                'peerCount' => 0,
            ];
        }
        if ($this->approvalPolicy === null || $this->users === null || $this->config === null) {
            $allowed = $drawerPerms['manage'];
            return [
                'authorized' => true,
                'self' => true,
                'allowed' => $allowed,
                'blocked' => !$allowed,
                'soleApprover' => $allowed,
                'strict' => $strict,
                'peerCount' => 0,
            ];
        }
        $rolePermissionsByRole = $this->rolePermissionMap();
        $eligible = function (UserDTO $user) use ($drawer, $nodes, $node, $rolePermissionsByRole): bool {
            $base = $this->permissionsForUser($user, $drawer, $rolePermissionsByRole, null, true);
            $candidateNode = $this->nodePermissionsForUser($user, $drawer, $nodes, $node, $rolePermissionsByRole);
            if (!($candidateNode['publish'] || $candidateNode['manage'])) {
                return false;
            }
            return $node->restricted
                ? $base['manage']
                : ($base['manage'] || $base['publish']);
        };
        $verdict = $this->approvalPolicy->verdict($ctx, true, '', [], $eligible);
        return ['authorized' => true, ...$verdict];
    }

    public function requireView(AuthContextDTO $ctx, DrawerDTO $drawer): void
    {
        if (!$this->canView($ctx, $drawer)) {
            throw HttpException::forbidden('You do not have permission to view this drawer.');
        }
    }

    public function requireEdit(AuthContextDTO $ctx, DrawerDTO $drawer): void
    {
        if (!$this->canView($ctx, $drawer) || !$this->canEdit($ctx, $drawer->id)) {
            throw HttpException::forbidden('You do not have permission to edit this drawer.');
        }
    }

    public function requireManage(AuthContextDTO $ctx, DrawerDTO $drawer): void
    {
        if (!$this->canManage($ctx, $drawer->id)) {
            throw HttpException::forbidden('You do not have permission to manage this drawer.');
        }
    }

    public function requireManageAny(AuthContextDTO $ctx): void
    {
        if (!$this->canManageDrawers($ctx)) {
            throw HttpException::forbidden('You do not have permission to create or manage drawers.');
        }
    }

    private function drawer(AuthContextDTO $ctx, string $drawerId): ?DrawerDTO
    {
        return $this->drawers?->findDrawer($ctx->tenant->id, $drawerId);
    }

    /** @param array{principalType?:string,principalId?:string,role?:string} $entry */
    private function principalMatches(AuthContextDTO $ctx, array $entry): bool
    {
        $type = (string) ($entry['principalType'] ?? '');
        $id = trim((string) ($entry['principalId'] ?? ''));
        if ($id === '') {
            return false;
        }
        if ($type === 'user') {
            return $ctx->user->id === $id;
        }
        if ($type === 'group') {
            return in_array($id, $ctx->user->groupIds, true);
        }
        if ($type === 'directory_group') {
            return $this->directoryGroupMatches($id, $ctx->user->directoryGroups);
        }
        return false;
    }

    /** @param array{principalType?:string,principalId?:string,role?:string} $entry */
    private function principalMatchesUser(UserDTO $user, array $entry): bool
    {
        $type = (string) ($entry['principalType'] ?? '');
        $id = trim((string) ($entry['principalId'] ?? ''));
        if ($id === '') {
            return false;
        }
        if ($type === 'user') {
            return $user->id === $id;
        }
        if ($type === 'group') {
            return in_array($id, $user->groupIds, true);
        }
        if ($type === 'directory_group') {
            return $this->directoryGroupMatches($id, $user->directoryGroups);
        }
        return false;
    }

    /** @param array{principalType?:string,principalId?:string,role?:string} $entry */
    private function principalMatchesPrincipal(string $principalType, string $principalId, array $entry): bool
    {
        $type = (string) ($entry['principalType'] ?? '');
        $id = trim((string) ($entry['principalId'] ?? ''));
        if ($type !== $principalType || $id === '') {
            return false;
        }
        if ($type === 'directory_group') {
            return $this->directoryGroupMatches($id, [$principalId]);
        }
        return mb_strtolower($id) === mb_strtolower(trim($principalId));
    }

    /** @param string[] $userGroups */
    public function directoryGroupMatches(string $mappingGroup, array $userGroups): bool
    {
        $wantedFull = mb_strtolower(trim($mappingGroup));
        $wantedCn = $this->groupCommonName($mappingGroup);
        foreach ($userGroups as $group) {
            $candidate = mb_strtolower(trim((string) $group));
            if ($candidate === '' || $wantedFull === '') {
                continue;
            }
            if ($candidate === $wantedFull) {
                return true;
            }
            $candidateCn = $this->groupCommonName((string) $group);
            if ($wantedCn !== '' && ($candidateCn === $wantedCn || $candidate === $wantedCn || $wantedFull === $candidateCn)) {
                return true;
            }
        }
        return false;
    }

    private function groupCommonName(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\s*cn\s*=\s*([^,]+)/i', $value, $m) === 1) {
            return mb_strtolower(trim(stripslashes(trim($m[1]))));
        }
        return mb_strtolower($value);
    }
}
