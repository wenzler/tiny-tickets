<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Dto\WorkItemDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Project-scoped permission adapter for Scope Crepe.
 *
 * ProjectAccessService maps stored project role assignments and
 * project_access.json ACL entries into scope_crepe AppModel capability decisions
 * and exposes object access maps for API responses and previews. AppModel
 * role-pack capabilities own the role definitions; project/ACL row scope stays
 * here as the domain constraint layer.
 */
final class ProjectAccessService
{
    public const ACCESS_FILE = 'project_access.json';
    private const ACCESS_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly ?ProjectRepositoryInterface $projects = null,
        private readonly ?StorageInterface $store = null,
        private readonly ?UserRepositoryInterface $users = null,
        private readonly ?GroupRepositoryInterface $groups = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly bool $readOnly = false,
    ) {
    }

    public function authorization(): ?AuthorizationService
    {
        return $this->authorization;
    }

    /** @return array<string, string[]> */
    public function roleGrants(): array
    {
        return ProjectPolicies::roleOperationGrants();
    }

    /** @return array<string, string> */
    public function roleLabels(): array
    {
        $out = [];
        foreach (array_keys($this->roleGrants()) as $role) {
            $out[$role] = ProjectPolicies::roleLabel($role);
        }
        return $out;
    }

    /** @return array<int, array{value:string,label:string,operations:string[]}> */
    public function roleOptions(): array
    {
        return ProjectPolicies::roleOptions($this->roleGrants());
    }

    public function roleAllowsOperation(string $role, string $operation): bool
    {
        $grants = $this->roleGrants();
        return in_array($operation, is_array($grants[$role] ?? null) ? $grants[$role] : [], true);
    }

    private function isValidRole(string $role): bool
    {
        return array_key_exists($role, $this->roleGrants()) || in_array($role, ProjectPolicies::roleIds(), true);
    }

    private function roleAllowsPermission(AuthContextDTO $ctx, string $role, string $permission): bool
    {
        $operation = ProjectPolicies::operationForPermission($permission);
        if ($operation !== null && array_key_exists($role, $this->roleGrants())) {
            if ($this->roleAllowsOperation($role, $operation)) {
                return true;
            }
            if (in_array($operation, ['work', 'ceremony'], true) && $this->roleAllowsOperation($role, 'manage')) {
                return true;
            }
            return false;
        }
        return $ctx->roleAllows($role, $permission);
    }

    public function can(AuthContextDTO $ctx, string $permission, ?string $projectId = null): bool
    {
        $operation = ProjectPolicies::operationForPermission($permission);
        if ($operation !== null) {
            return $this->decideProjectOperation($ctx, $operation, $projectId);
        }
        if (!$ctx->tokenAllows($permission)) {
            return false;
        }
        if ($ctx->tenantCan($permission)) {
            return true;
        }
        if ($projectId === null || $projectId === '') {
            return false;
        }
        if ($ctx->allowsScoped($permission, RoleAssignmentDTO::SCOPE_PROJECT, [$projectId])) {
            return true;
        }
        return $this->aclAllowsPermission($ctx, $projectId, $permission);
    }

    private function decideProjectOperation(AuthContextDTO $ctx, string $operation, string|ProjectDTO|null $project): bool
    {
        if (!$this->tokenAllowsOperation($ctx, $operation)) {
            return false;
        }
        $projectId = $project instanceof ProjectDTO ? $project->id : (is_string($project) ? $project : null);
        if ($operation === 'create' && ($projectId === null || $projectId === '')) {
            return $this->tenantAllowsCapability($ctx, 'app:scope_crepe:projects.manage');
        }
        $projectIdText = $projectId ?? '';
        if ($projectIdText === '') {
            $core = $this->corePermissionsForContext($ctx, '');
            $map = ProjectPolicies::projectOperationMap($core, false);
            return (bool) ($map[$operation] ?? false);
        }
        $dto = $project instanceof ProjectDTO ? $project : $this->projects?->find($ctx->tenant->id, $projectIdText);
        $archived = $dto?->archived ?? false;
        $core = $this->corePermissionsForContext($ctx, $projectIdText);
        $map = ProjectPolicies::projectOperationMap($core, false);
        if ($archived) {
            // Legacy policy constraints deny edit/archive/access management on
            // archived projects while the manage capability itself remains
            // visible to break-glass/restore callers; row access maps redact
            // archived mutation actions explicitly.
            $map['update'] = false;
            $map['archive'] = false;
            $map['access_manage'] = false;
        }
        return (bool) ($map[$operation] ?? false);
    }

    private function tokenAllowsOperation(AuthContextDTO $ctx, string $operation): bool
    {
        if ($ctx->tokenAbilities === null || in_array('*', $ctx->tokenAbilities, true)) {
            return true;
        }
        $permissions = match ($operation) {
            'view' => ['app:scope_crepe:projects.view'],
            'work' => ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'],
            'ceremony' => ['app:scope_crepe:projects.ceremonies', 'app:scope_crepe:projects.manage'],
            'manage', 'create', 'update', 'archive', 'restore', 'access_manage', 'preview' => ['app:scope_crepe:projects.manage'],
            default => ['app:scope_crepe:projects.view', 'app:scope_crepe:projects.work', 'app:scope_crepe:projects.ceremonies', 'app:scope_crepe:projects.manage'],
        };
        foreach ($permissions as $permission) {
            if ($ctx->tokenAllows($permission)) {
                return true;
            }
        }
        return false;
    }

    private function tenantAllowsCapability(AuthContextDTO $ctx, string $permission): bool
    {
        if (!$ctx->tokenAllows($permission)) {
            return false;
        }
        if ($ctx->tenantCan($permission)) {
            return true;
        }
        foreach (($ctx->user?->assignments ?? []) as $assignment) {
            if (!in_array($assignment->scopeType, [RoleAssignmentDTO::SCOPE_TENANT, RoleAssignmentDTO::SCOPE_ALL_TENANTS], true)) {
                continue;
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT
                && $assignment->scopeId !== null && $assignment->scopeId !== ''
                && $assignment->scopeId !== $ctx->tenant->id) {
                continue;
            }
            if ($this->roleAllowsPermission($ctx, $assignment->role, $permission)) {
                return true;
            }
        }
        return $ctx->isMasterAdmin() && $ctx->tokenAllows($permission);
    }

    /** @return string[] */
    public function projectRolesForContext(AuthContextDTO $ctx, string $projectId): array
    {
        $roleGrants = $this->roleGrants();
        $roles = [];
        foreach (($ctx->user?->assignments ?? []) as $assignment) {
            if (!isset($roleGrants[$assignment->role])) {
                continue;
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT
                || $assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS
                || ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT && $assignment->scopeId === $projectId)) {
                $roles[$assignment->role] = true;
            }
        }
        if ($ctx->user !== null) {
            foreach ($this->aclEntriesForProject($ctx->tenant->id, $projectId) as $entry) {
                $role = (string) ($entry['role'] ?? '');
                if (isset($roleGrants[$role]) && $this->principalMatchesUser($ctx->user, $entry)) {
                    $roles[$role] = true;
                }
            }
        }
        return array_keys($roles);
    }

    /**
     * ACL-derived capability assignments projected for the AppModel runtime.
     * Project/ACL row scope remains enforced by ProjectAccessService; the
     * projected assignment only lets the coarse AppModel method edge reach it.
     *
     * @return array<int, array{principalId:string,principalKind:string,roleId:string,scopeType:string,scopeId:?string,tenantId:string,id:string}>
     */
    public function capabilityAssignmentsForUser(string $tenantId, UserDTO $user): array
    {
        if ($this->store === null) {
            return [];
        }
        $roleGrants = $this->roleGrants();
        $doc = $this->store->readTenant($tenantId, self::ACCESS_FILE, self::ACCESS_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $item) {
            if (!is_array($item) || ($item['tenantId'] ?? null) !== $tenantId || !is_string($item['projectId'] ?? null)) {
                continue;
            }
            foreach ((is_array($item['entries'] ?? null) ? $item['entries'] : []) as $entry) {
                if (!is_array($entry) || !$this->principalMatchesUser($user, $entry)) {
                    continue;
                }
                $role = (string) ($entry['role'] ?? '');
                if (!isset($roleGrants[$role])) {
                    continue;
                }
                $key = $item['projectId'] . ':' . $role;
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
                    'id' => 'project-acl:' . $item['projectId'] . ':' . $user->id . ':' . $role,
                ];
            }
        }
        return array_values($out);
    }

    public function canView(AuthContextDTO $ctx, ?string $projectId = null): bool
    {
        return $this->can($ctx, 'app:scope_crepe:projects.view', $projectId);
    }

    public function canWork(AuthContextDTO $ctx, ?string $projectId = null): bool
    {
        return $this->can($ctx, 'app:scope_crepe:projects.work', $projectId) || $this->can($ctx, 'app:scope_crepe:projects.manage', $projectId);
    }

    public function canCeremony(AuthContextDTO $ctx, ?string $projectId = null): bool
    {
        return $this->can($ctx, 'app:scope_crepe:projects.ceremonies', $projectId) || $this->can($ctx, 'app:scope_crepe:projects.manage', $projectId);
    }

    public function canManage(AuthContextDTO $ctx, ?string $projectId = null): bool
    {
        return $this->can($ctx, 'app:scope_crepe:projects.manage', $projectId);
    }

    /** True when the actor can create a new project (tenant-wide manage capability). */
    public function canCreate(AuthContextDTO $ctx): bool
    {
        return $this->decideProjectOperation($ctx, 'create', null);
    }

    public function requireView(AuthContextDTO $ctx, ?string $projectId = null): void
    {
        if (!$this->canView($ctx, $projectId)) {
            throw HttpException::forbidden('You do not have permission to view this project.');
        }
    }

    public function requireViewAny(AuthContextDTO $ctx): void
    {
        if (!$this->canViewAny($ctx)) {
            throw HttpException::forbidden('You do not have permission to view projects.');
        }
    }

    public function requireWork(AuthContextDTO $ctx, ?string $projectId = null): void
    {
        if (!$this->canWork($ctx, $projectId)) {
            throw HttpException::forbidden('You do not have permission to update project work.');
        }
    }

    public function requireCeremony(AuthContextDTO $ctx, ?string $projectId = null): void
    {
        if (!$this->canCeremony($ctx, $projectId)) {
            throw HttpException::forbidden('You do not have permission to run project ceremonies.');
        }
    }

    public function requireManage(AuthContextDTO $ctx, ?string $projectId = null): void
    {
        if (!$this->canManage($ctx, $projectId)) {
            throw HttpException::forbidden('You do not have permission to manage this project.');
        }
    }

    public function canViewAny(AuthContextDTO $ctx): bool
    {
        if (!$ctx->tokenAllows('app:scope_crepe:projects.view')) {
            return false;
        }
        if ($this->decideProjectOperation($ctx, 'view', null)) {
            return true;
        }
        return $this->accessibleProjectIds($ctx, 'app:scope_crepe:projects.view') !== [];
    }

    /**
     * Project ids the actor can access for a permission, or null when the
     * permission is tenant-wide (all projects).
     *
     * @return string[]|null
     */
    public function accessibleProjectIds(AuthContextDTO $ctx, string $permission): ?array
    {
        if (!$ctx->tokenAllows($permission)) {
            return [];
        }
        if ($ctx->tenantCan($permission)) {
            return null;
        }
        $ids = [];
        foreach ($ctx->user->assignments as $assignment) {
            if ($assignment->scopeType !== RoleAssignmentDTO::SCOPE_PROJECT || $assignment->scopeId === null) {
                continue;
            }
            if ($this->roleAllowsPermission($ctx, $assignment->role, $permission) && !in_array($assignment->scopeId, $ids, true)) {
                $ids[] = $assignment->scopeId;
            }
        }
        if ($this->store !== null) {
            $doc = $this->store->readTenant($ctx->tenant->id, self::ACCESS_FILE, self::ACCESS_DOC);
            foreach (($doc['items'] ?? []) as $item) {
                if (!is_array($item) || ($item['tenantId'] ?? null) !== $ctx->tenant->id || !is_string($item['projectId'] ?? null)) {
                    continue;
                }
                foreach ((is_array($item['entries'] ?? null) ? $item['entries'] : []) as $entry) {
                    if (!is_array($entry) || !$this->principalMatches($ctx, $entry)) {
                        continue;
                    }
                    $role = (string) ($entry['role'] ?? '');
                    if ($role !== '' && $this->roleAllowsPermission($ctx, $role, $permission) && !in_array($item['projectId'], $ids, true)) {
                        $ids[] = $item['projectId'];
                    }
                }
            }
        }
        return $ids;
    }

    /** True when the actor is listed as project lead/member or has a project-scoped role for the project. */
    public function isMember(AuthContextDTO $ctx, ProjectDTO $project): bool
    {
        if ($ctx->user->id === $project->leadId || in_array($ctx->user->id, $project->memberIds, true)) {
            return true;
        }
        foreach ($ctx->user->assignments as $assignment) {
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT && $assignment->scopeId === $project->id) {
                return true;
            }
        }
        foreach ($this->aclEntriesForProject($ctx->tenant->id, $project->id) as $entry) {
            if ($this->principalMatches($ctx, $entry)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int, array<string, mixed>> */
    public function aclEntriesForProject(string $tenantId, string $projectId): array
    {
        if ($this->store === null) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::ACCESS_FILE, self::ACCESS_DOC);
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId && ($item['projectId'] ?? null) === $projectId) {
                return array_values(array_filter(is_array($item['entries'] ?? null) ? $item['entries'] : [], 'is_array'));
            }
        }
        return [];
    }

    private function aclAllowsPermission(AuthContextDTO $ctx, string $projectId, string $permission): bool
    {
        foreach ($this->aclEntriesForProject($ctx->tenant->id, $projectId) as $entry) {
            if (!$this->principalMatches($ctx, $entry)) {
                continue;
            }
            $role = (string) ($entry['role'] ?? '');
            if ($role !== '' && $this->roleAllowsPermission($ctx, $role, $permission)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $entry */
    public function principalMatches(AuthContextDTO $ctx, array $entry): bool
    {
        return $this->principalMatchesUser($ctx->user, $entry);
    }

    /** @param array<string, mixed> $entry */
    public function principalMatchesUser(UserDTO $user, array $entry): bool
    {
        $type = (string) ($entry['principalType'] ?? '');
        $principalId = trim((string) ($entry['principalId'] ?? ''));
        if ($principalId === '') {
            return false;
        }
        if ($type === 'user') {
            return $principalId === $user->id;
        }
        if ($type === 'group') {
            return in_array($principalId, $user->groupIds, true);
        }
        if ($type === 'directory_group') {
            return $this->directoryGroupMatches($user->directoryGroups, $principalId);
        }
        return false;
    }

    /** @param string[] $userGroups */
    public function directoryGroupMatches(array $userGroups, string $principalId): bool
    {
        $target = strtolower(trim($principalId));
        if ($target === '') {
            return false;
        }
        $targetCn = $this->directoryCn($principalId);
        foreach ($userGroups as $group) {
            $candidate = strtolower(trim((string) $group));
            if ($candidate === '') {
                continue;
            }
            if ($candidate === $target) {
                return true;
            }
            $candidateCn = $this->directoryCn((string) $group);
            if ($targetCn !== null && $candidateCn !== null && $targetCn === $candidateCn) {
                return true;
            }
            if ($targetCn !== null && $candidate === $targetCn) {
                return true;
            }
            if ($candidateCn !== null && $target === $candidateCn) {
                return true;
            }
        }
        return false;
    }

    private function directoryCn(string $value): ?string
    {
        if (preg_match('/^CN=([^,]+)/i', trim($value), $m) === 1) {
            return strtolower(trim($m[1]));
        }
        return null;
    }

    /** @return array{view:bool,work:bool,ceremony:bool,manage:bool} */
    private function corePermissionsForContext(AuthContextDTO $ctx, string $projectId): array
    {
        return $this->corePermissionsForUser($ctx->user, $ctx->tenant->id, $projectId);
    }

    /** @return array{view:bool,work:bool,ceremony:bool,manage:bool} */
    private function corePermissionsForUser(UserDTO $user, string $tenantId, string $projectId): array
    {
        $roleGrants = $this->roleGrants();
        $roles = [];
        foreach ($user->assignments as $assignment) {
            if (!isset($roleGrants[$assignment->role])) {
                continue;
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT
                || ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT && $assignment->scopeId === $projectId)) {
                $roles[$assignment->role] = true;
            }
        }
        foreach ($this->aclEntriesForProject($tenantId, $projectId) as $entry) {
            $role = (string) ($entry['role'] ?? '');
            if (isset($roleGrants[$role]) && $this->principalMatchesUser($user, $entry)) {
                $roles[$role] = true;
            }
        }
        $core = ProjectPolicies::effectiveCoreFromRoles($roleGrants, array_keys($roles));
        if (in_array('core:tenant_administrator', $user->roles, true) || in_array('core:master_administrator', $user->roles, true)) {
            $core = array_fill_keys(ProjectPolicies::CORE_OPERATIONS, true);
        }
        return $core;
    }

    /** @return array<string, bool> */
    public function projectAccessMap(AuthContextDTO $ctx, ProjectDTO|string $project): array
    {
        $dto = $project instanceof ProjectDTO ? $project : $this->projects?->find($ctx->tenant->id, $project);
        $projectId = $dto?->id ?? ($project instanceof ProjectDTO ? $project->id : (string) $project);
        $archived = $dto?->archived ?? false;
        $core = $this->corePermissionsForContext($ctx, $projectId);
        return $this->applyTokenAbilities($ctx, ProjectPolicies::projectOperationMap($core, $archived), 'project');
    }

    /** @return array<string, bool> */
    public function previewAccessMap(AuthContextDTO $ctx, ProjectDTO $project): array
    {
        $core = $this->corePermissionsForContext($ctx, $project->id);
        $manage = (bool) ($core['manage'] ?? false) && $this->tokenAllowsOperation($ctx, 'manage');
        return [
            'read' => $manage,
            'manage' => $manage && !$project->archived,
        ];
    }

    /** @return array<string, bool> */
    public function workItemAccessMap(AuthContextDTO $ctx, WorkItemDTO $item, ?ProjectDTO $project = null): array
    {
        $projectId = $project?->id ?? $item->projectId;
        $core = $this->corePermissionsForContext($ctx, $projectId);
        $archivedProject = $project?->archived ?? false;
        return $this->applyTokenAbilities($ctx, ProjectPolicies::workItemOperationMap($core, $item->archived, $archivedProject), 'work_item');
    }

    /** @return array<string, bool> */
    public function sprintAccessMap(AuthContextDTO $ctx, SprintDTO $sprint, ?ProjectDTO $project = null): array
    {
        $projectId = $project?->id ?? $sprint->projectId;
        $core = $this->corePermissionsForContext($ctx, $projectId);
        $archivedProject = $project?->archived ?? false;
        return $this->applyTokenAbilities($ctx, ProjectPolicies::sprintOperationMap($core, $sprint, $archivedProject), 'sprint');
    }

    /** @return array<string, bool> */
    public function standupAccessMap(AuthContextDTO $ctx, ProjectDTO $project): array
    {
        $core = $this->corePermissionsForContext($ctx, $project->id);
        return $this->applyTokenAbilities($ctx, ProjectPolicies::standupOperationMap($core, $project->archived), 'standup');
    }

    /** @return array<string, bool> */
    public function standupSessionAccessMap(AuthContextDTO $ctx, ProjectDTO $project): array
    {
        $core = $this->corePermissionsForContext($ctx, $project->id);
        $work = ((bool) ($core['work'] ?? false) || (bool) ($core['manage'] ?? false)) && !$project->archived;
        return $this->applyTokenAbilities($ctx, ['read' => (bool) ($core['view'] ?? false), 'manage' => $work], 'standup_session');
    }

    /** @return array<string, bool> */
    public function ceremonyAccessMap(AuthContextDTO $ctx, ProjectDTO $project, ?string $ceremonyId = null, bool $isRecord = false): array
    {
        $core = $this->corePermissionsForContext($ctx, $project->id);
        return $this->applyTokenAbilities($ctx, ProjectPolicies::ceremonyOperationMap($core, $project->archived, $isRecord), 'ceremony');
    }

    /** @return array<string, bool> */
    public function ceremonyRecordAccessMap(AuthContextDTO $ctx, ProjectDTO $project, ?string $recordId = null): array
    {
        $core = $this->corePermissionsForContext($ctx, $project->id);
        $view = (bool) ($core['view'] ?? false);
        return ['read' => $view, 'edit' => false, 'export' => $view];
    }

    /** @return array<string, bool> */
    public function prince2WorkspaceAccessMap(AuthContextDTO $ctx, ProjectDTO $project, bool $assignedBoardRole = false): array
    {
        $core = $this->corePermissionsForContext($ctx, $project->id);
        return $this->applyTokenAbilities($ctx, ProjectPolicies::prince2OperationMap($core, $project->archived, $assignedBoardRole), 'prince2_governance');
    }

    /** @return array<string, bool> */
    public function prince2ItemAccessMap(AuthContextDTO $ctx, ProjectDTO $project, string $id, string $status = 'open', string $objectType = 'prince2_product'): array
    {
        $core = $this->corePermissionsForContext($ctx, $project->id);
        $work = ((bool) ($core['work'] ?? false) || (bool) ($core['manage'] ?? false)) && !$project->archived;
        $locked = $objectType === 'prince2_register'
            ? in_array($status, ['closed', 'realised'], true)
            : $status === 'closed';
        $writable = $work && !$locked;
        return $this->applyTokenAbilities($ctx, [
            'read' => (bool) ($core['view'] ?? false),
            'create' => $work,
            'update' => $writable,
            'delete' => $writable,
        ], 'prince2_item');
    }

    /** @return array<string, bool> */
    public function prince2DecisionAccessMap(AuthContextDTO $ctx, ProjectDTO $project, string $id, bool $isException, bool $canDecide): array
    {
        $core = $this->corePermissionsForContext($ctx, $project->id);
        $work = ((bool) ($core['work'] ?? false) || (bool) ($core['manage'] ?? false)) && !$project->archived;
        return $this->applyTokenAbilities($ctx, [
            'read' => (bool) ($core['view'] ?? false),
            'create' => $work,
            'decide' => $work && $canDecide && !$project->archived,
        ], 'prince2_decision');
    }

    public function canPrince2Decision(AuthContextDTO $ctx, ProjectDTO $project, bool $isBoardMember, bool $isException): bool
    {
        $manage = $this->canManage($ctx, $project->id) && !$project->archived;
        $canDecide = $isBoardMember || (!$isException && $manage);
        $map = $this->prince2DecisionAccessMap($ctx, $project, 'decision', $isException, $canDecide);
        return (bool) ($map['decide'] ?? false);
    }

    /** @return array<string, bool> */
    public function portfolioAccessMap(AuthContextDTO $ctx, string $objectType = 'portfolio_roadmap'): array
    {
        unset($objectType);
        return [
            'read' => $ctx->canAny(['app:scope_crepe:projects.view', 'app:scope_crepe:projects.manage']) && $this->tokenAllowsOperation($ctx, 'view'),
            'create_epic' => $ctx->canAny(['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage']) && $this->tokenAllowsOperation($ctx, 'work'),
        ];
    }

    /** @param array<string,bool> $map @return array<string,bool> */
    private function applyTokenAbilities(AuthContextDTO $ctx, array $map, string $objectType): array
    {
        if ($ctx->tokenAbilities === null || in_array('*', $ctx->tokenAbilities, true)) {
            return $map;
        }
        foreach ($map as $operation => $allowed) {
            if (!$allowed) {
                continue;
            }
            if (!$this->tokenAllowsMapOperation($ctx, $objectType, (string) $operation)) {
                $map[$operation] = false;
            }
        }
        return $map;
    }

    private function tokenAllowsMapOperation(AuthContextDTO $ctx, string $objectType, string $operation): bool
    {
        $view = ['app:scope_crepe:projects.view'];
        $work = ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'];
        $ceremony = ['app:scope_crepe:projects.ceremonies', 'app:scope_crepe:projects.manage'];
        $manage = ['app:scope_crepe:projects.manage'];
        $permissions = match ($objectType) {
            'project' => match ($operation) {
                'view' => $view,
                'work' => $work,
                'ceremony' => $ceremony,
                'manage', 'create', 'update', 'archive', 'restore', 'access_manage', 'preview' => $manage,
                default => $view,
            },
            'work_item' => in_array($operation, ['read', 'dependency_reference'], true) ? $view : $work,
            'sprint' => $operation === 'read' ? $view : $ceremony,
            'standup', 'standup_session' => $operation === 'read' ? $view : $work,
            'ceremony' => $operation === 'read' ? $view : $work,
            'ceremony_record' => $view,
            'prince2_governance' => match ($operation) {
                'read' => $view,
                'manage' => $manage,
                'decide' => array_merge($view, $manage),
                default => $work,
            },
            'prince2_item' => $operation === 'read' ? $view : $work,
            'prince2_decision' => match ($operation) {
                'read', 'decide' => array_merge($view, $manage),
                default => $work,
            },
            default => array_merge($view, $work, $ceremony, $manage),
        };
        foreach ($permissions as $permission) {
            if ($ctx->tokenAllows($permission)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, bool> */
    public function projectResourceHeaderAccess(AuthContextDTO $ctx, ProjectDTO $project): array
    {
        return $this->projectAccessMap($ctx, $project);
    }

    /** @return array<string, mixed> */
    public function listAccess(AuthContextDTO $ctx, string $projectId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->requireManage($ctx, $project->id);
        $doc = $this->accessDocument($ctx->tenant->id, $project->id);
        $roleGrants = $this->roleGrants();
        $roleLabels = $this->roleLabels();
        $users = [];
        foreach (($this->users?->forTenant($ctx->tenant->id) ?? []) as $user) {
            $users[$user->id] = $user;
        }
        $groups = [];
        foreach (($this->groups?->forTenant($ctx->tenant->id) ?? []) as $group) {
            $groups[$group->id] = $group;
        }
        $entries = [];
        foreach ($doc['entries'] as $entry) {
            $type = (string) $entry['principalType'];
            $principalId = (string) $entry['principalId'];
            $role = (string) $entry['role'];
            $label = $principalId;
            $effective = true;
            if ($type === 'user') {
                $label = $users[$principalId]->name ?? $principalId;
                $effective = isset($users[$principalId]) && $users[$principalId]->active;
            } elseif ($type === 'group') {
                $label = $groups[$principalId]->name ?? $principalId;
                $effective = isset($groups[$principalId]);
            }
            $entries[] = [
                'id' => (string) ($entry['id'] ?? ''),
                'principalType' => $type,
                'principalId' => $principalId,
                'role' => $role,
                'effective' => $effective,
                'createdAt' => $entry['createdAt'] ?? null,
                'createdBy' => $entry['createdBy'] ?? null,
            ];
        }
        $directAssignments = [];
        foreach ($users as $user) {
            foreach ($user->assignments as $assignment) {
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT && $assignment->scopeId === $project->id && isset($roleGrants[$assignment->role])) {
                    $directAssignments[] = [
                        'userId' => $user->id,
                        'userName' => $user->name,
                        'active' => $user->active,
                        'role' => $assignment->role,
                        'source' => 'users-page',
                    ];
                }
            }
        }
        $roleOptions = [];
        foreach ($this->roleOptions() as $role) {
            $roleOptions[] = ['value' => $role['value'], 'label' => $role['label']];
        }
        $requests = [];
        $preview = [];
        $managerCount = 0;
        foreach ($users as $user) {
            if (!$user->active) {
                continue;
            }
            $roles = [];
            $sources = [];
            foreach ($user->assignments as $assignment) {
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT && $assignment->scopeId === $project->id && isset($roleGrants[$assignment->role])) {
                    $roles[$assignment->role] = true;
                    $sources['users-page'] = true;
                }
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT && isset($roleGrants[$assignment->role])) {
                    $roles[$assignment->role] = true;
                    $sources['tenant-role'] = true;
                }
            }
            foreach ($doc['entries'] as $entry) {
                $type = (string) ($entry['principalType'] ?? '');
                $principalId = trim((string) ($entry['principalId'] ?? ''));
                $role = (string) ($entry['role'] ?? '');
                if (!isset($roleGrants[$role])) {
                    continue;
                }
                $matches = ($type === 'user' && $principalId === $user->id)
                    || ($type === 'group' && in_array($principalId, $user->groupIds, true))
                    || ($type === 'directory_group' && $this->directoryGroupMatches($user->directoryGroups, $principalId));
                if ($matches) {
                    $roles[$role] = true;
                    $sources['project-acl'] = true;
                }
            }
            $tenantAdmin = in_array('core:tenant_administrator', $user->roles, true) || in_array('core:master_administrator', $user->roles, true);
            $core = ProjectPolicies::effectiveCoreFromRoles($roleGrants, array_keys($roles));
            if ($tenantAdmin) {
                $core = array_fill_keys(ProjectPolicies::CORE_OPERATIONS, true);
            }
            $grants = [
                'view' => (bool) ($core['view'] ?? false),
                'work' => (bool) ($core['work'] ?? false) || (bool) ($core['manage'] ?? false),
                'ceremony' => (bool) ($core['ceremony'] ?? false) || (bool) ($core['manage'] ?? false),
                'manage' => (bool) ($core['manage'] ?? false),
            ];
            if ($grants['manage'] && !$tenantAdmin) {
                $managerCount++;
            }
            if ($roles !== [] || $tenantAdmin) {
                $preview[] = [
                    'userId' => $user->id,
                    'userName' => $user->name,
                    'email' => $user->email,
                    'roles' => array_keys($roles),
                    'sources' => array_keys($sources),
                    'tenantAdminOverride' => $tenantAdmin,
                    'permissions' => $grants,
                    'access' => ProjectPolicies::projectOperationMap($core, $project->archived),
                ];
            }
        }
        usort($preview, static fn (array $a, array $b): int => strnatcasecmp($a['userName'], $b['userName']));
        $warnings = [];
        if ($managerCount < 2) {
            $warnings[] = $managerCount <= 0
                ? 'No active project manager is mapped. Tenant administrators retain break-glass escalation.'
                : 'Only one active project manager is mapped. Add a backup project manager; tenant administrators retain break-glass escalation.';
        }
        foreach ($entries as $entry) {
            if (!$entry['effective']) {
                $roleLabel = $roleLabels[$entry['role']] ?? ProjectPolicies::roleLabel($entry['role']);
                $warnings[] = sprintf('ACL entry %s (%s) references an inactive or missing principal.', $entry['principalId'], $roleLabel);
            }
        }
        $canManage = $this->canManage($ctx, $project->id) && !$project->archived;
        return [
            'project' => [
                'id' => $project->id,
                'key' => $project->key,
                'name' => $project->name,
                'archived' => $project->archived,
                'access' => $this->projectAccessMap($ctx, $project),
            ],
            'entries' => $entries,
            'directAssignments' => $directAssignments,
            'effectivePreview' => $preview,
            'roleOptions' => $roleOptions,
            'users' => array_values(array_map(static fn ($u): array => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'active' => $u->active], array_filter($users, static fn ($u): bool => $u->active))),
            'groups' => array_values(array_map(static fn ($g): array => ['id' => $g->id, 'name' => $g->name, 'code' => $g->code, 'active' => $g->active], array_filter($groups, static fn ($g): bool => $g->active))),
            'warnings' => $warnings,
            'adminCoverage' => ['activeProjectManagers' => $managerCount, 'tenantAdminBreakGlass' => true],
            'events' => array_slice(array_reverse($doc['events']), 0, 100),
            'permissions' => ['canManage' => $canManage],
            'access' => $this->previewAccessMap($ctx, $project),
        ];
    }

    /** @return array<string, mixed> */
    public function updateAccess(AuthContextDTO $ctx, string $projectId, array $input): array
    {
        $this->assertWritable();
        $project = $this->projectOrFail($ctx, $projectId);
        $this->requireManage($ctx, $project->id);
        if ($project->archived) {
            throw HttpException::conflict('Archived projects are read-only.', 'project_archived');
        }
        if (!is_array($input['entries'] ?? null)) {
            throw HttpException::validation(['entries' => 'Access entries must be a list.']);
        }
        $users = [];
        foreach (($this->users?->forTenant($ctx->tenant->id) ?? []) as $user) {
            $users[$user->id] = $user;
        }
        $groups = [];
        foreach (($this->groups?->forTenant($ctx->tenant->id) ?? []) as $group) {
            $groups[$group->id] = $group;
        }
        $clean = [];
        $seen = [];
        $now = Dates::now();
        foreach ($input['entries'] as $index => $raw) {
            if (!is_array($raw)) {
                throw HttpException::validation(['entries' => sprintf('Access row %d is invalid.', $index + 1)]);
            }
            $type = (string) ($raw['principalType'] ?? '');
            $principalId = trim((string) ($raw['principalId'] ?? ''));
            $role = (string) ($raw['role'] ?? '');
            if (!in_array($type, ['user', 'group', 'directory_group'], true)) {
                throw HttpException::validation(['entries' => sprintf('Access row %d: select user, support group or directory group.', $index + 1)]);
            }
            if (!$this->isValidRole($role)) {
                throw HttpException::validation(['entries' => sprintf('Access row %d: select a valid project role.', $index + 1)]);
            }
            if ($principalId === '' || ($type === 'directory_group' && mb_strlen($principalId) > 500)) {
                throw HttpException::validation(['entries' => sprintf('Access row %d: choose or enter a principal.', $index + 1)]);
            }
            if ($type === 'user') {
                $user = $users[$principalId] ?? null;
                if ($user === null || !$user->active) {
                    throw HttpException::validation(['entries' => sprintf('Access row %d: select an active user from this tenant.', $index + 1)]);
                }
                $principalId = $user->id;
            } elseif ($type === 'group') {
                $group = $groups[$principalId] ?? null;
                if ($group === null || !$group->active) {
                    throw HttpException::validation(['entries' => sprintf('Access row %d: select an active support group from this tenant.', $index + 1)]);
                }
                $principalId = $group->id;
            }
            $key = $type . '|' . mb_strtolower($principalId) . '|' . $role;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = [
                'id' => Ids::new('paclrow'),
                'principalType' => $type,
                'principalId' => $principalId,
                'role' => $role,
                'createdBy' => $ctx->user->id,
                'createdAt' => $now,
            ];
            if (count($clean) > 200) {
                throw HttpException::validation(['entries' => 'A maximum of 200 project access entries is supported.']);
            }
        }
        $doc = $this->accessDocument($ctx->tenant->id, $project->id);
        $doc['entries'] = $clean;
        $doc['updatedAt'] = $now;
        $doc['updatedBy'] = $ctx->user->id;
        $doc['events'][] = [
            'id' => Ids::new('pace'),
            'type' => 'access_updated',
            'at' => $now,
            'by' => $ctx->user->id,
            'byName' => $ctx->user->name,
            'summary' => sprintf('Project access updated with %d entr%s.', count($clean), count($clean) === 1 ? 'y' : 'ies'),
            'entryCount' => count($clean),
        ];
        $doc['events'] = array_slice($doc['events'], -100);
        $this->saveAccessDocument($ctx->tenant->id, $project->id, $doc);
        return $this->listAccess($ctx, $project->id);
    }

    /** @return array<int, array<string, mixed>> */
    public function exportAccessForTenant(string $tenantId): array
    {
        if ($this->store === null) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::ACCESS_FILE, self::ACCESS_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<string, string> $projectMap
     * @param array<string, string> $userMap
     * @param array<string, string> $groupMap
     */
    public function importAccessForTenant(array $items, string $tenantId, array $projectMap, array $userMap, array $groupMap, bool $dry = false): int
    {
        if ($this->store === null) {
            return 0;
        }
        $roleGrants = $this->roleGrants();
        $count = 0;
        foreach ($items as $raw) {
            if (!is_array($raw) || !is_string($raw['projectId'] ?? null)) {
                continue;
            }
            $mappedProject = $projectMap[$raw['projectId']] ?? null;
            if ($mappedProject === null) {
                continue;
            }
            $entries = [];
            foreach ((is_array($raw['entries'] ?? null) ? $raw['entries'] : []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $type = (string) ($entry['principalType'] ?? '');
                $principalId = (string) ($entry['principalId'] ?? '');
                $role = (string) ($entry['role'] ?? '');
                if (!isset($roleGrants[$role]) || $principalId === '') {
                    continue;
                }
                if ($type === 'user') {
                    $principalId = $userMap[$principalId] ?? null;
                    if ($principalId === null) {
                        continue;
                    }
                } elseif ($type === 'group') {
                    $principalId = $groupMap[$principalId] ?? null;
                    if ($principalId === null) {
                        continue;
                    }
                } elseif ($type !== 'directory_group') {
                    continue;
                }
                $entries[] = [
                    'id' => Ids::new('paclrow'),
                    'principalType' => $type,
                    'principalId' => $principalId,
                    'role' => $role,
                    'createdBy' => isset($entry['createdBy']) && is_string($entry['createdBy']) ? ($userMap[$entry['createdBy']] ?? null) : null,
                    'createdAt' => $entry['createdAt'] ?? Dates::now(),
                ];
            }
            $events = [];
            foreach ((is_array($raw['events'] ?? null) ? $raw['events'] : []) as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $events[] = [
                    'id' => Ids::new('pace'),
                    'type' => 'access_updated',
                    'at' => (string) ($event['at'] ?? Dates::now()),
                    'by' => isset($event['by']) && is_string($event['by']) ? ($userMap[$event['by']] ?? null) : null,
                    'byName' => (string) ($event['byName'] ?? ''),
                    'summary' => (string) ($event['summary'] ?? 'Project access updated.'),
                    'entryCount' => (int) ($event['entryCount'] ?? count($entries)),
                ];
            }
            $doc = [
                'entries' => $entries,
                'events' => $events,
                'updatedAt' => (string) ($raw['updatedAt'] ?? Dates::now()),
                'updatedBy' => isset($raw['updatedBy']) && is_string($raw['updatedBy']) ? ($userMap[$raw['updatedBy']] ?? null) : null,
            ];
            $count++;
            if (!$dry) {
                $this->saveAccessDocument($tenantId, $mappedProject, $doc);
            }
        }
        return $count;
    }

    private function projectOrFail(AuthContextDTO $ctx, string $projectId): ProjectDTO
    {
        if ($this->projects === null) {
            throw HttpException::notFound('Project not found.', 'project_not_found');
        }
        $project = $this->projects->find($ctx->tenant->id, $projectId);
        if ($project === null) {
            throw HttpException::notFound('Project not found.', 'project_not_found');
        }
        return $project;
    }

    /** @return array{entries:array<int,array<string,mixed>>,events:array<int,array<string,mixed>>,updatedAt:?string,updatedBy:?string} */
    private function accessDocument(string $tenantId, string $projectId): array
    {
        if ($this->store !== null) {
            $doc = $this->store->readTenant($tenantId, self::ACCESS_FILE, self::ACCESS_DOC);
            foreach (($doc['items'] ?? []) as $item) {
                if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId && ($item['projectId'] ?? null) === $projectId) {
                    return [
                        'entries' => array_values(array_filter(is_array($item['entries'] ?? null) ? $item['entries'] : [], 'is_array')),
                        'events' => array_values(array_filter(is_array($item['events'] ?? null) ? $item['events'] : [], 'is_array')),
                        'updatedAt' => is_string($item['updatedAt'] ?? null) ? $item['updatedAt'] : null,
                        'updatedBy' => is_string($item['updatedBy'] ?? null) ? $item['updatedBy'] : null,
                    ];
                }
            }
        }
        return ['entries' => [], 'events' => [], 'updatedAt' => null, 'updatedBy' => null];
    }

    private function saveAccessDocument(string $tenantId, string $projectId, array $doc): void
    {
        if ($this->store === null) {
            return;
        }
        $this->store->mutateTenant($tenantId, self::ACCESS_FILE, static function (array &$root) use ($tenantId, $projectId, $doc): void {
            $root['version'] = 1;
            $root['items'] = is_array($root['items'] ?? null) ? $root['items'] : [];
            $item = [
                'id' => 'pacl_' . $projectId,
                'tenantId' => $tenantId,
                'projectId' => $projectId,
                'entries' => array_values($doc['entries'] ?? []),
                'events' => array_values($doc['events'] ?? []),
                'updatedAt' => $doc['updatedAt'] ?? Dates::now(),
                'updatedBy' => $doc['updatedBy'] ?? null,
            ];
            foreach ($root['items'] as $index => $row) {
                if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['projectId'] ?? null) === $projectId) {
                    $root['items'][$index] = $item;
                    return;
                }
            }
            $root['items'][] = $item;
        }, self::ACCESS_DOC);
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Project access cannot be changed.', 'read_only');
        }
    }
}
