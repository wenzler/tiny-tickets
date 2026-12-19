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
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Project-scoped permission checks layered on top of the shared scoped role
 * assignments. Tenant-wide project roles (e.g. tenant administrator) apply to
 * every project; project roles assigned with scopeType=project apply only to
 * that project.
 */
final class ProjectAccessService
{
    public const ACCESS_FILE = 'project_access.json';
    private const ACCESS_DOC = ['version' => 1, 'items' => []];
    private const ROLE_LABELS = [
        'app:scope_crepe:project_manager' => 'Project manager',
        'app:scope_crepe:project_product_owner' => 'Project product owner',
        'app:scope_crepe:project_coordinator' => 'Project coordinator',
        'app:scope_crepe:project_member' => 'Project member',
    ];
    private const ROLE_GRANTS = [
        'app:scope_crepe:project_manager' => ['view' => true, 'work' => true, 'ceremony' => true, 'manage' => true],
        'app:scope_crepe:project_product_owner' => ['view' => true, 'work' => true, 'ceremony' => true, 'manage' => false],
        'app:scope_crepe:project_coordinator' => ['view' => true, 'work' => true, 'ceremony' => true, 'manage' => false],
        'app:scope_crepe:project_member' => ['view' => true, 'work' => true, 'ceremony' => false, 'manage' => false],
    ];

    public function __construct(
        private readonly ?ProjectRepositoryInterface $projects = null,
        private readonly ?StorageInterface $store = null,
        private readonly ?UserRepositoryInterface $users = null,
        private readonly ?GroupRepositoryInterface $groups = null,
    ) {
    }

    public function can(AuthContextDTO $ctx, string $permission, ?string $projectId = null): bool
    {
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
        return $this->aclAllows($ctx, $projectId, $permission);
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
        return $ctx->tenantCan('app:scope_crepe:projects.manage');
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
        if ($ctx->tenantCan('app:scope_crepe:projects.view')) {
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
            if ($ctx->roleAllows($assignment->role, $permission) && !in_array($assignment->scopeId, $ids, true)) {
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
                    if ($role !== '' && $ctx->roleAllows($role, $permission) && !in_array($item['projectId'], $ids, true)) {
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

    private function aclAllows(AuthContextDTO $ctx, string $projectId, string $permission): bool
    {
        foreach ($this->aclEntriesForProject($ctx->tenant->id, $projectId) as $entry) {
            if (!$this->principalMatches($ctx, $entry)) {
                continue;
            }
            $role = (string) ($entry['role'] ?? '');
            if ($role !== '' && $ctx->roleAllows($role, $permission)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $entry */
    public function principalMatches(AuthContextDTO $ctx, array $entry): bool
    {
        $type = (string) ($entry['principalType'] ?? '');
        $principalId = trim((string) ($entry['principalId'] ?? ''));
        if ($principalId === '') {
            return false;
        }
        if ($type === 'user') {
            return $principalId === $ctx->user->id;
        }
        if ($type === 'group') {
            return in_array($principalId, $ctx->user->groupIds, true);
        }
        if ($type === 'directory_group') {
            return $this->directoryGroupMatches($ctx->user->directoryGroups, $principalId);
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

    /** @return array<string, mixed> */
    public function listAccess(AuthContextDTO $ctx, string $projectId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->requireManage($ctx, $project->id);
        $doc = $this->accessDocument($ctx->tenant->id, $project->id);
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
                'principalLabel' => $label,
                'role' => $role,
                'roleLabel' => self::ROLE_LABELS[$role] ?? $role,
                'effective' => $effective,
                'createdAt' => $entry['createdAt'] ?? null,
                'createdBy' => $entry['createdBy'] ?? null,
            ];
        }
        $directAssignments = [];
        foreach ($users as $user) {
            foreach ($user->assignments as $assignment) {
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT && $assignment->scopeId === $project->id && isset(self::ROLE_LABELS[$assignment->role])) {
                    $directAssignments[] = [
                        'userId' => $user->id,
                        'userName' => $user->name,
                        'active' => $user->active,
                        'role' => $assignment->role,
                        'roleLabel' => self::ROLE_LABELS[$assignment->role],
                        'source' => 'users-page',
                    ];
                }
            }
        }
        $roleOptions = [];
        foreach (self::ROLE_LABELS as $roleId => $label) {
            $roleOptions[] = ['value' => $roleId, 'label' => $label];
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
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT && $assignment->scopeId === $project->id && isset(self::ROLE_GRANTS[$assignment->role])) {
                    $roles[$assignment->role] = true;
                    $sources['users-page'] = true;
                }
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT && isset(self::ROLE_GRANTS[$assignment->role])) {
                    $roles[$assignment->role] = true;
                    $sources['tenant-role'] = true;
                }
            }
            // Match ACL entries directly against this user's id, group memberships and directory groups.
            foreach ($doc['entries'] as $entry) {
                $type = (string) ($entry['principalType'] ?? '');
                $principalId = trim((string) ($entry['principalId'] ?? ''));
                $role = (string) ($entry['role'] ?? '');
                if (!isset(self::ROLE_GRANTS[$role])) {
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
            $grants = ['view' => false, 'work' => false, 'ceremony' => false, 'manage' => false];
            foreach (array_keys($roles) as $role) {
                foreach (self::ROLE_GRANTS[$role] as $key => $allowed) {
                    if ($allowed) {
                        $grants[$key] = true;
                    }
                }
            }
            if ($tenantAdmin) {
                $grants = ['view' => true, 'work' => true, 'ceremony' => true, 'manage' => true];
            }
            if ($grants['manage'] && !$tenantAdmin) {
                $managerCount++;
            }
            if ($roles !== [] || $tenantAdmin) {
                $preview[] = [
                    'userId' => $user->id,
                    'userName' => $user->name,
                    'email' => $user->email,
                    'roles' => array_values(array_map(static fn (string $role): string => self::ROLE_LABELS[$role] ?? $role, array_keys($roles))),
                    'sources' => array_keys($sources),
                    'tenantAdminOverride' => $tenantAdmin,
                    'permissions' => $grants,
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
                $warnings[] = sprintf('ACL entry %s (%s) references an inactive or missing principal.', $entry['principalLabel'], $entry['roleLabel']);
            }
        }
        return [
            'project' => ['id' => $project->id, 'key' => $project->key, 'name' => $project->name, 'archived' => $project->archived],
            'entries' => $entries,
            'directAssignments' => $directAssignments,
            'effectivePreview' => $preview,
            'roleOptions' => $roleOptions,
            'users' => array_values(array_map(static fn ($u): array => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'active' => $u->active], array_filter($users, static fn ($u): bool => $u->active))),
            'groups' => array_values(array_map(static fn ($g): array => ['id' => $g->id, 'name' => $g->name, 'code' => $g->code, 'active' => $g->active], array_filter($groups, static fn ($g): bool => $g->active))),
            'warnings' => $warnings,
            'adminCoverage' => ['activeProjectManagers' => $managerCount, 'tenantAdminBreakGlass' => true],
            'events' => array_slice(array_reverse($doc['events']), 0, 100),
            'permissions' => ['canManage' => $this->canManage($ctx, $project->id) && !$project->archived],
        ];
    }

    /** @return array<string, mixed> */
    public function updateAccess(AuthContextDTO $ctx, string $projectId, array $input): array
    {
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
            if (!isset(self::ROLE_LABELS[$role])) {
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
                if (!isset(self::ROLE_LABELS[$role]) || $principalId === '') {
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
}
