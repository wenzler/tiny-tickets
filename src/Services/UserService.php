<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\ApiTokenDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * User administration backed by the secrets.json user repository.
 *
 * Roles are assigned with scopes (tenant, support queue or CI). Directory
 * (LDAP/AD) connections and tenant administrator appointments are controlled
 * by master administrators; tenant administrators manage local users and
 * non-administrative roles inside their tenant.
 */
final class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly ItsmConfig $config,
        private readonly ?AssetRepositoryInterface $assets = null,
        private readonly ?TenantDirectoryRepositoryInterface $directories = null,
    ) {
    }

    /** @return UserDTO[] */
    public function list(AuthContextDTO $ctx): array
    {
        $this->requireManage($ctx);
        $users = $this->users->forTenant($ctx->tenant->id);
        usort($users, static fn (UserDTO $a, UserDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $users;
    }

    public function create(AuthContextDTO $ctx, array $input): UserDTO
    {
        $this->requireManage($ctx);
        $now = Dates::now();
        $errors = [];

        $name = $this->validName($input, null, $errors);
        $email = $this->validEmail($input, null, $errors);
        $title = Input::str($input, 'title', '') ?? '';
        if (mb_strlen($title) > 100) {
            $errors['title'] = 'Job title must be 100 characters or fewer.';
        }

        $assignments = $this->resolveAssignments($ctx, $input, null, $errors);
        $assignmentField = array_key_exists('assignments', $input)
            ? 'assignments'
            : (array_key_exists('roles', $input) ? 'roles' : (array_key_exists('role', $input) ? 'role' : 'assignments'));
        if (!isset($errors[$assignmentField])) {
            $this->assertCanAssignRoles($ctx, $assignments, [], $errors, $assignmentField);
        }

        $groupIds = $this->validGroupIds($input['groupIds'] ?? [], $ctx->tenant->id, $errors, 'groupIds');

        $authSource = strtolower(trim((string) ($input['authSource'] ?? 'local')));
        if (!in_array($authSource, ['local', 'ldap'], true)) {
            $errors['authSource'] = 'Select a valid authentication source.';
            $authSource = 'local';
        }
        $externalId = isset($input['externalId']) && is_string($input['externalId']) ? trim($input['externalId']) : null;
        if ($externalId === '') {
            $externalId = null;
        }
        $directoryId = null;
        if ($authSource === 'ldap') {
            if (!$ctx->isMasterAdmin()) {
                $errors['authSource'] = 'Only master administrators can provision LDAP / Active Directory users.';
            }
            if ($externalId === null) {
                $errors['externalId'] = 'An LDAP directory entry identifier is required.';
            }
            $directory = $this->directories?->find($ctx->tenant->id);
            if ($directory === null) {
                $errors['authSource'] = 'Configure the tenant LDAP / Active Directory connection before adding directory users.';
            } else {
                $directoryId = $directory->id;
            }
        }

        $password = (string) ($input['password'] ?? '');
        $passwordHash = '';
        if ($authSource === 'local') {
            $problem = Input::passwordProblem($password);
            if ($problem !== null) {
                $errors['password'] = $problem;
            } else {
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            }
        }
        $active = array_key_exists('active', $input) ? Input::bool($input['active'], true) : true;

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $user = new UserDTO(
            id: Ids::new('usr'),
            tenantId: $ctx->tenant->id,
            name: $name,
            email: $email,
            title: $title,
            passwordHash: $passwordHash,
            roles: [],
            groupIds: $groupIds,
            active: $active,
            createdAt: $now,
            updatedAt: $now,
            lastLoginAt: null,
            assignments: $assignments,
            authSource: $authSource,
            externalId: $externalId,
            directoryId: $directoryId,
        );
        $this->users->save($user);
        return $user;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): UserDTO
    {
        $this->requireManage($ctx);
        $user = $this->users->findById($id);
        if ($user === null || $user->tenantId !== $ctx->tenant->id) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }

        $isSelf = $user->id === $ctx->user->id;
        $targetIsMaster = $user->hasRole(Roles::MASTER);
        $targetIsTenantAdmin = $user->hasRole(Roles::TENANT_ADMIN);
        if (($targetIsMaster || $targetIsTenantAdmin) && !$ctx->isMasterAdmin() && !$isSelf) {
            throw HttpException::forbidden('Only master administrators can edit administrative accounts.');
        }

        $errors = [];
        $name = $this->validName($input, $user, $errors);
        $email = $this->validEmail($input, $user, $errors);
        $title = Input::has($input, 'title') ? (Input::str($input, 'title', '') ?? '') : $user->title;
        if (mb_strlen($title) > 100) {
            $errors['title'] = 'Job title must be 100 characters or fewer.';
        }

        $assignments = $this->resolveAssignments($ctx, $input, $user, $errors);
        $assignmentsErrorKey = array_key_exists('roles', $input) && !array_key_exists('assignments', $input) ? 'roles' : 'assignments';
        if (isset($errors[$assignmentsErrorKey]) || isset($errors['roles']) || isset($errors['assignments'])) {
            $assignments = $user->assignments;
        } elseif ($isSelf && !$this->assignmentsEqual($assignments, $user->assignments)) {
            $errors[$assignmentsErrorKey] = 'You cannot change your own roles or role scopes.';
            $assignments = $user->assignments;
        } else {
            $this->assertCanAssignRoles($ctx, $assignments, $user->assignments, $errors, $assignmentsErrorKey);
            if (isset($errors[$assignmentsErrorKey])) {
                $assignments = $user->assignments;
            } elseif ($user->active && !$this->hasRoleInAssignments($assignments, Roles::MASTER)
                && $this->users->countActiveWithRole(Roles::MASTER) <= 1) {
                $errors[$assignmentsErrorKey] = 'At least one active master administrator is required.';
                $assignments = $user->assignments;
            }
        }

        $authSource = $user->authSource;
        if (array_key_exists('authSource', $input)) {
            $candidate = strtolower(trim((string) $input['authSource']));
            if ($candidate !== $user->authSource) {
                if (!$ctx->isMasterAdmin()) {
                    $errors['authSource'] = 'Only master administrators can change a user authentication source.';
                } elseif (!in_array($candidate, ['local', 'ldap'], true)) {
                    $errors['authSource'] = 'Select a valid authentication source.';
                } else {
                    $authSource = $candidate;
                }
            }
        }
        $externalId = $user->externalId;
        if (array_key_exists('externalId', $input)) {
            $candidate = is_string($input['externalId']) ? trim($input['externalId']) : '';
            $externalId = $candidate !== '' ? $candidate : null;
        }
        $directoryId = $user->directoryId;
        if ($authSource === 'ldap') {
            if (!$ctx->isMasterAdmin()) {
                $errors['authSource'] = 'Only master administrators can provision LDAP / Active Directory users.';
            }
            if ($externalId === null) {
                $errors['externalId'] = 'An LDAP directory entry identifier is required.';
            }
            $directory = $this->directories?->find($ctx->tenant->id);
            if ($directory === null) {
                $errors['authSource'] = 'Configure the tenant LDAP / Active Directory connection before using directory users.';
            } else {
                $directoryId = $directory->id;
            }
        } else {
            $directoryId = null;
        }

        $active = $user->active;
        if (Input::has($input, 'active')) {
            $candidate = Input::bool($input['active'], $user->active);
            if ($candidate !== $active) {
                $remainsMaster = $this->hasRoleInAssignments($assignments, Roles::MASTER);
                if ($isSelf && !$candidate) {
                    $errors['active'] = 'You cannot deactivate your own account.';
                } elseif (!$candidate && $targetIsMaster && $remainsMaster && $this->users->countActiveWithRole(Roles::MASTER) <= 1) {
                    $errors['active'] = 'At least one active master administrator is required.';
                } else {
                    $active = $candidate;
                }
            }
        }

        $groupIds = $user->groupIds;
        if (Input::has($input, 'groupIds')) {
            $groupIds = $this->validGroupIds($input['groupIds'] ?? [], $ctx->tenant->id, $errors, 'groupIds');
        }

        $passwordHash = $user->passwordHash;
        if (array_key_exists('password', $input) && is_string($input['password']) && $input['password'] !== '') {
            if ($authSource === 'ldap') {
                $errors['password'] = 'LDAP / Active Directory users authenticate against the directory, not a local password.';
            } else {
                $problem = Input::passwordProblem($input['password']);
                if ($problem !== null) {
                    $errors['password'] = $problem;
                } else {
                    $passwordHash = password_hash($input['password'], PASSWORD_DEFAULT);
                }
            }
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $user->name = $name;
        $user->email = $email;
        $user->title = $title;
        $user->assignments = $assignments;
        $user->roles = array_values(array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $assignments)));
        $user->groupIds = $groupIds;
        $user->active = $active;
        $user->passwordHash = $passwordHash;
        $user->authSource = $authSource;
        $user->externalId = $externalId;
        $user->directoryId = $directoryId;
        $user->updatedAt = Dates::now();
        $this->users->save($user);
        return $user;
    }

    /** Deactivate rather than delete so incident history and audit trails stay intact. */
    public function deactivate(AuthContextDTO $ctx, string $id): UserDTO
    {
        return $this->update($ctx, $id, ['active' => false]);
    }

    public function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->can('admin.users')) {
            throw HttpException::forbidden('You do not have permission to manage users.');
        }
    }

    /**
     * Create a personal API token for a user. The plaintext value is returned
     * once; only its SHA-256 hash is stored.
     *
     * @return array{token:string, apiToken:ApiTokenDTO}
     */
    public function createApiToken(AuthContextDTO $ctx, string $userId, array $input): array
    {
        $user = $this->users->findById($userId);
        if ($user === null || $user->tenantId !== $ctx->tenant->id) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        if ($user->id !== $ctx->user->id) {
            $this->requireManage($ctx);
            if (($user->hasRole(Roles::MASTER) || $user->hasRole(Roles::TENANT_ADMIN)) && !$ctx->isMasterAdmin()) {
                throw HttpException::forbidden('Only master administrators can manage tokens for administrative accounts.');
            }
        }

        $errors = [];
        $name = trim(Input::str($input, 'name', '') ?? '');
        if (mb_strlen($name) < 1 || mb_strlen($name) > 80) {
            $errors['name'] = 'Enter a token name between 1 and 80 characters.';
        }
        $type = strtolower(trim(Input::str($input, 'type', ApiTokenDTO::TYPE_FULL) ?? ApiTokenDTO::TYPE_FULL));
        if (!in_array($type, ApiTokenDTO::TYPES, true)) {
            $errors['type'] = 'Select a valid token type.';
        }
        $abilities = ApiTokenDTO::abilitiesForType($type);
        if ($abilities !== null) {
            $rolePermissions = $this->config->permissionsForRoles($user->roles);
            foreach ($abilities as $ability) {
                if (!in_array('*', $rolePermissions, true) && !in_array($ability, $rolePermissions, true)) {
                    $errors['type'] = sprintf(
                        'This user’s roles do not grant the %s capability required by the selected token type.',
                        $ability
                    );
                    break;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $plain = 'tt_' . bin2hex(random_bytes(24));
        $token = new ApiTokenDTO(
            id: Ids::new('tok'),
            name: $name,
            type: $type,
            abilities: $abilities,
            tokenHash: hash('sha256', $plain),
            createdAt: Dates::now(),
        );
        $user->apiTokens[] = $token;
        $user->updatedAt = Dates::now();
        $this->users->save($user);
        return ['token' => $plain, 'apiToken' => $token];
    }

    /** @return ApiTokenDTO[] */
    public function listApiTokens(AuthContextDTO $ctx, string $userId): array
    {
        $user = $this->users->findById($userId);
        if ($user === null || $user->tenantId !== $ctx->tenant->id) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        if ($user->id !== $ctx->user->id) {
            $this->requireManage($ctx);
        }
        return $user->apiTokens;
    }

    public function revokeApiToken(AuthContextDTO $ctx, string $userId, string $tokenId): UserDTO
    {
        $user = $this->users->findById($userId);
        if ($user === null || $user->tenantId !== $ctx->tenant->id) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        if ($user->id !== $ctx->user->id) {
            $this->requireManage($ctx);
            if (($user->hasRole(Roles::MASTER) || $user->hasRole(Roles::TENANT_ADMIN)) && !$ctx->isMasterAdmin()) {
                throw HttpException::forbidden('Only master administrators can manage tokens for administrative accounts.');
            }
        }
        $before = count($user->apiTokens);
        $user->apiTokens = array_values(array_filter($user->apiTokens, static fn (ApiTokenDTO $t): bool => $t->id !== $tokenId));
        if (count($user->apiTokens) === $before) {
            throw HttpException::notFound('API token not found.', 'token_not_found');
        }
        $user->updatedAt = Dates::now();
        $this->users->save($user);
        return $user;
    }

    /**
     * Resolve role assignments from either `assignments` (role + scope) or
     * legacy `roles` / `role` arrays (tenant-wide).
     *
     * @return RoleAssignmentDTO[]
     */
    private function resolveAssignments(AuthContextDTO $ctx, array $input, ?UserDTO $existing, array &$errors): array
    {
        $field = 'assignments';
        $raw = null;
        if (array_key_exists('assignments', $input)) {
            $raw = is_array($input['assignments']) ? $input['assignments'] : [];
        } elseif (array_key_exists('roles', $input)) {
            $field = 'roles';
            $raw = [];
            foreach (Input::stringList($input['roles']) as $role) {
                $raw[] = ['role' => $role, 'scopeType' => RoleAssignmentDTO::SCOPE_TENANT, 'scopeId' => null];
            }
        } elseif (array_key_exists('role', $input)) {
            $field = 'role';
            $raw = [['role' => (string) $input['role'], 'scopeType' => RoleAssignmentDTO::SCOPE_TENANT, 'scopeId' => null]];
        } else {
            if ($existing !== null) {
                return $existing->assignments;
            }
            $errors['assignments'] = 'Assign at least one role.';
            return [];
        }

        if (!is_array($raw) || $raw === []) {
            $errors[$field] = $field === 'assignments' ? 'Assign at least one role.' : 'Select at least one role.';
            return [];
        }

        $validRoles = $this->config->roleIds();
        $validGroups = [];
        foreach ($this->groups->forTenant($ctx->tenant->id) as $group) {
            $validGroups[$group->id] = true;
        }
        $validAssets = [];
        if ($this->assets !== null) {
            foreach ($this->assets->forTenant($ctx->tenant->id) as $asset) {
                $validAssets[$asset->id] = true;
            }
        }

        $out = [];
        foreach ($raw as $item) {
            $assignment = RoleAssignmentDTO::fromArray($item);
            if ($assignment === null) {
                $errors[$field] = 'One or more role assignments are invalid.';
                return [];
            }
            if (!in_array($assignment->role, $validRoles, true)) {
                $errors[$field] = $field === 'assignments' ? 'One or more selected roles are invalid.' : 'Select a valid role.';
                return [];
            }
            if (!in_array($assignment->scopeType, RoleAssignmentDTO::SCOPE_TYPES, true)) {
                $errors[$field] = 'Select a valid role scope.';
                return [];
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_QUEUE && !isset($validGroups[$assignment->scopeId ?? ''])) {
                $errors[$field] = 'One or more scoped support queues do not exist in this tenant.';
                return [];
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_CI && !isset($validAssets[$assignment->scopeId ?? ''])) {
                $errors[$field] = 'One or more scoped configuration items do not exist in this tenant.';
                return [];
            }
            $out[$assignment->key()] = $assignment;
        }
        return array_values($out);
    }

    /**
     * @param RoleAssignmentDTO[] $next
     * @param RoleAssignmentDTO[] $current
     */
    private function assertCanAssignRoles(AuthContextDTO $ctx, array $next, array $current, array &$errors, string $field): void
    {
        $privileged = [Roles::MASTER, Roles::TENANT_ADMIN];
        $nextRoles = array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $next));
        $currentRoles = array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $current));

        foreach ($privileged as $role) {
            $had = in_array($role, $currentRoles, true);
            $has = in_array($role, $nextRoles, true);
            if (!$ctx->isMasterAdmin() && ($had || $has) && $had !== $has) {
                $errors[$field] = sprintf('Only master administrators can grant or revoke the %s role.', $this->config->roleLabel($role));
                return;
            }
            if (!$ctx->isMasterAdmin() && $has && !$had) {
                $errors[$field] = sprintf('Only master administrators can grant the %s role.', $this->config->roleLabel($role));
                return;
            }
        }
        if (!$ctx->isMasterAdmin()) {
            foreach ($privileged as $role) {
                if (in_array($role, $nextRoles, true) && !in_array($role, $currentRoles, true)) {
                    $errors[$field] = sprintf('Only master administrators can grant the %s role.', $this->config->roleLabel($role));
                    return;
                }
            }
        }
    }

    /** @param RoleAssignmentDTO[] $assignments */
    private function hasRoleInAssignments(array $assignments, string $role): bool
    {
        foreach ($assignments as $assignment) {
            if ($assignment->role === $role) {
                return true;
            }
        }
        return false;
    }

    /** @param RoleAssignmentDTO[] $a @param RoleAssignmentDTO[] $b */
    private function assignmentsEqual(array $a, array $b): bool
    {
        $left = array_map(static fn (RoleAssignmentDTO $x): string => $x->key(), $a);
        $right = array_map(static fn (RoleAssignmentDTO $x): string => $x->key(), $b);
        sort($left);
        sort($right);
        return $left === $right;
    }

    private function validName(array $input, ?UserDTO $existing, array &$errors): string
    {
        $name = Input::has($input, 'name') || $existing === null ? (Input::str($input, 'name', '') ?? '') : $existing->name;
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Full name must be between 2 and 100 characters.';
        }
        return $name;
    }

    private function validEmail(array $input, ?UserDTO $existing, array &$errors): string
    {
        $email = Input::has($input, 'email') || $existing === null
            ? strtolower(Input::str($input, 'email', '') ?? '')
            : $existing->email;
        if (!Input::isEmail($email)) {
            $errors['email'] = 'Enter a valid email address.';
            return $email;
        }
        $owner = $this->users->findByEmail($email);
        if ($owner !== null && $owner->id !== $existing?->id) {
            $errors['email'] = 'This email address is already registered.';
        }
        return $email;
    }

    /** @return string[] */
    private function validGroupIds(mixed $raw, string $tenantId, array &$errors, string $field): array
    {
        $groupIds = Input::stringList($raw);
        $known = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $known[$group->id] = true;
        }
        foreach ($groupIds as $groupId) {
            if (!isset($known[$groupId])) {
                $errors[$field] = 'One or more selected support groups do not exist in this tenant.';
                break;
            }
        }
        return $groupIds;
    }
}
