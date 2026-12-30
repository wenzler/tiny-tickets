<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Auth\UserDirectoryManager;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Contracts\ProjectReferenceContractInterface;
use TinyTickets\Contracts\DrawerReferenceContractInterface;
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
 * Roles are assigned with scopes (tenant, support queue or CI). Master
 * administrators are global accounts above tenants (`tenantId: null`) and
 * always local. Tenant users stay inside one tenant namespace (local or LDAP)
 * and tenant administrators manage non-administrative users in their tenant.
 */
final class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly ItsmConfig $config,
        private readonly ?AssetRepositoryInterface $assets = null,
        private readonly ?UserDirectoryManager $directoryManager = null,
        private readonly ?CustomerService $customers = null,
        private readonly ?DirectoryService $directoryService = null,
        private readonly ?ProjectReferenceContractInterface $projectReferences = null,
        private readonly ?DrawerReferenceContractInterface $drawerReferences = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?TenantQuotaService $quotas = null,
        private readonly ?RelationResolverService $relations = null,
        private ?RolePackRegistry $rolePacks = null) {
    }

    public function setRolePackRegistry(?RolePackRegistry $rolePacks): void
    {
        $this->rolePacks = $rolePacks;
    }

    /** @return string[] */
    private function permissionsForRoles(array $roles): array
    {
        $out = [];
        foreach ($roles as $roleId) {
            $permissions = $this->config->permissionsForRole((string) $roleId);
            if ($this->rolePacks !== null) {
                foreach ($this->rolePacks->roleDefinitions() as $id => $role) {
                    if ($id !== (string) $roleId) {
                        continue;
                    }
                    foreach (array_merge($role->capabilities, is_array($role->metadata['authContextPermissions'] ?? null) ? $role->metadata['authContextPermissions'] : []) as $permission) {
                        if (is_string($permission) && trim($permission) !== '' && !in_array(trim($permission), $permissions, true)) {
                            $permissions[] = trim($permission);
                        }
                    }
                }
                foreach ($this->rolePacks->mappedCapabilitiesForRole((string) $roleId) as $permission) {
                    if (!in_array($permission, $permissions, true)) {
                        $permissions[] = $permission;
                    }
                }
            }
            foreach ($permissions as $permission) {
                if (!in_array($permission, $out, true)) {
                    $out[] = $permission;
                }
            }
        }
        return $out;
    }

    private function isPlatformScopedRole(string $role): bool
    {
        if ($this->config->roleIsPlatformScoped($role)) {
            return true;
        }
        $definition = $this->rolePacks?->role($role);
        if ($definition === null) {
            return false;
        }
        if (($definition->metadata['platformScoped'] ?? false) === true) {
            return true;
        }
        return in_array('platform', $definition->allowedScopes, true);
    }

    /** @return string[] */
    private function platformScopedRoleIds(): array
    {
        $ids = $this->config->platformScopedRoleIds();
        if ($this->rolePacks !== null) {
            foreach ($this->rolePacks->roleDefinitions() as $roleId => $role) {
                if (($role->metadata['platformScoped'] ?? false) === true
                    || in_array('platform', $role->allowedScopes, true)) {
                    if (($role->metadata['assignable'] ?? true) !== false && !in_array($roleId, $ids, true)) {
                        $ids[] = $roleId;
                    }
                }
            }
        }
        return $ids;
    }

    private function canManagePrivileged(AuthContextDTO $ctx): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'core_user', 'manage_privileged', CorePolicies::userObject(['id' => 'privileged']));
        }
        return $ctx->isPlatformAdmin();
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
        $email = $this->validEmail($input, null, $errors, $ctx->tenant->id);
        $title = Input::str($input, 'title', '') ?? '';
        if (mb_strlen($title) > 100) {
            $errors['title'] = 'Job title must be 100 characters or fewer.';
        }
        $phone = trim(Input::str($input, 'phone', '') ?? '');
        if (mb_strlen($phone) > 60) {
            $errors['phone'] = 'Phone must be 60 characters or fewer.';
        }
        $location = trim(Input::str($input, 'location', '') ?? '');
        if (mb_strlen($location) > 120) {
            $errors['location'] = 'Location must be 120 characters or fewer.';
        }

        $assignments = $this->resolveAssignments($ctx, $input, null, $errors);
        $assignmentField = array_key_exists('assignments', $input)
            ? 'assignments'
            : (array_key_exists('roles', $input) ? 'roles' : (array_key_exists('role', $input) ? 'role' : 'assignments'));
        if (!isset($errors[$assignmentField])) {
            $this->assertCanAssignRoles($ctx, $assignments, [], $errors, $assignmentField);
        }

        $isMasterAccount = $this->hasRoleInAssignments($assignments, Roles::MASTER);
        $isPlatformAccount = $this->hasRoleInAssignments($assignments, Roles::PLATFORM_ADMIN);
        if ($isMasterAccount) {
            if ($this->canManagePrivileged($ctx)) {
                // Master administrators are global accounts above tenants.
                $errors['assignments'] = $this->validateMasterAssignments($assignments) ?? '';
                if ($errors['assignments'] === '') {
                    unset($errors['assignments']);
                }
            } else {
                $errors[$assignmentField] = 'Only platform administrators can grant the master administrator role.';
            }
        }
        if ($isPlatformAccount) {
            if ($this->canManagePrivileged($ctx)) {
                $errors['assignments'] = $this->validatePlatformAssignments($assignments) ?? '';
                if ($errors['assignments'] === '') {
                    unset($errors['assignments']);
                }
            } else {
                $errors[$assignmentField] = 'Only platform administrators can grant the platform administrator role.';
            }
        }
        $isGlobalAccount = $isMasterAccount || $isPlatformAccount;
        if ($isGlobalAccount && !isset($errors['email'])) {
            foreach ($this->users->findAllByEmail($email) as $owner) {
                $errors['email'] = 'This email address is already registered.';
                break;
            }
        }

        $groupIds = $isGlobalAccount ? [] : $this->validGroupIds($input['groupIds'] ?? [], $ctx->tenant->id, $errors, 'groupIds');
        if ($isGlobalAccount && Input::has($input, 'groupIds') && Input::stringList($input['groupIds'] ?? []) !== []) {
            $errors['groupIds'] = 'Platform and master administrators are control-plane accounts and cannot belong to tenant support groups.';
        }

        $accountType = strtolower(trim((string) ($input['accountType'] ?? 'person')));
        if (!in_array($accountType, ['person', 'service'], true)) {
            $errors['accountType'] = 'Select a valid account type.';
            $accountType = 'person';
        }
        $apiOnly = $accountType === 'service'
            ? true
            : Input::bool($input['apiOnly'] ?? $input['apiKeyOnly'] ?? false, false);
        if ($isGlobalAccount) {
            if ($accountType !== 'person') {
                $errors['accountType'] = 'Platform and master administrators must be interactive person accounts.';
            }
            if ($apiOnly) {
                $errors['apiOnly'] = 'Platform and master administrators cannot be API-key-only accounts.';
            }
            $accountType = 'person';
            $apiOnly = false;
        }

        $source = !$isGlobalAccount && $this->directoryManager !== null
            ? $this->directoryManager->resolveSource($ctx, $input, null, $assignments, $errors)
            : ['authSource' => 'local', 'externalId' => null, 'directoryId' => null];
        $authSource = $source['authSource'];
        $externalId = $source['externalId'];
        $directoryId = $source['directoryId'];

        $password = (string) ($input['password'] ?? '');
        $passwordHash = '';
        if ($authSource === 'oidc' && $password !== '') {
            $errors['password'] = 'OIDC single sign-on users authenticate through the identity provider, not a local password.';
        } elseif ($authSource === 'local' && !$apiOnly) {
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
        if (!$isGlobalAccount) {
            $this->quotas?->assertCanCreateUser($ctx->tenant->id);
        }

        $user = new UserDTO(
            id: Ids::new('usr'),
            tenantId: $isGlobalAccount ? null : $ctx->tenant->id,
            name: $name,
            email: $email,
            title: $title,
            passwordHash: $passwordHash,
            roles: [],
            groupIds: $isGlobalAccount ? [] : $groupIds,
            active: $active,
            createdAt: $now,
            updatedAt: $now,
            lastLoginAt: null,
            assignments: $assignments,
            authSource: $authSource,
            externalId: $externalId,
            directoryId: $directoryId,
            accountType: $accountType,
            apiOnly: $apiOnly,
            phone: $phone !== '' ? $phone : null,
            location: $location !== '' ? $location : null,
        );
        $this->users->save($user);
        if ($user->tenantId !== null) {
            $this->invalidateTeamRelations($user->tenantId, $user);
        }
        return $user;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): UserDTO
    {
        $this->requireManage($ctx);
        $user = $this->users->findById($id);
        if ($user === null) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        $isSelf = $user->id === $ctx->user->id;
        $targetIsMaster = $user->hasRole(Roles::MASTER);
        $targetIsPlatform = $user->hasRole(Roles::PLATFORM_ADMIN);
        $targetGlobal = $targetIsMaster || $targetIsPlatform;
        if ($targetIsMaster || $targetIsPlatform) {
            if (!$this->canManagePrivileged($ctx)) {
                throw HttpException::forbidden('Only platform administrators can edit platform or master administrators.');
            }
        } elseif ($user->tenantId !== $ctx->tenant->id) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        $targetIsTenantAdmin = $user->hasRole(Roles::TENANT_ADMIN);
        if ($targetIsTenantAdmin && !$this->canManagePrivileged($ctx) && !$isSelf) {
            throw HttpException::forbidden('Only platform administrators can edit administrative accounts.');
        }
        if ($user->hasRole('core:delegated_admin') && !$this->canManagePrivileged($ctx) && !$ctx->tenantCan('core:admin.users') && !$isSelf) {
            throw HttpException::forbidden('Only tenant administrators can edit delegated administrator accounts.');
        }

        $errors = [];
        $name = $this->validName($input, $user, $errors);
        $email = $this->validEmail($input, $user, $errors, $targetGlobal ? null : ($user->tenantId ?? $ctx->tenant->id));
        $title = Input::has($input, 'title') ? (Input::str($input, 'title', '') ?? '') : $user->title;
        if (mb_strlen($title) > 100) {
            $errors['title'] = 'Job title must be 100 characters or fewer.';
        }
        $phone = Input::has($input, 'phone') ? trim(Input::str($input, 'phone', '') ?? '') : ($user->phone ?? '');
        if (mb_strlen($phone) > 60) {
            $errors['phone'] = 'Phone must be 60 characters or fewer.';
        }
        $location = Input::has($input, 'location') ? trim(Input::str($input, 'location', '') ?? '') : ($user->location ?? '');
        if (mb_strlen($location) > 120) {
            $errors['location'] = 'Location must be 120 characters or fewer.';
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
            $targetMaster = $this->hasRoleInAssignments($assignments, Roles::MASTER);
            $targetPlatform = $this->hasRoleInAssignments($assignments, Roles::PLATFORM_ADMIN);
            if (isset($errors[$assignmentsErrorKey])) {
                $assignments = $user->assignments;
            } elseif ($targetIsMaster && !$targetMaster) {
                $errors[$assignmentsErrorKey] = 'Master administrators exist above tenants and cannot be demoted to tenant roles. Deactivate the account instead.';
                $assignments = $user->assignments;
            } elseif (!$targetIsMaster && $targetMaster) {
                $errors[$assignmentsErrorKey] = 'Master administrators are global accounts; create a separate master administrator account instead.';
                $assignments = $user->assignments;
            } elseif ($targetIsPlatform && !$targetPlatform) {
                $errors[$assignmentsErrorKey] = 'Platform administrators are control-plane accounts and cannot be demoted to tenant roles. Deactivate the account instead.';
                $assignments = $user->assignments;
            } elseif (!$targetIsPlatform && $targetPlatform) {
                $errors[$assignmentsErrorKey] = 'Platform administrators are control-plane accounts; create a separate platform administrator account instead.';
                $assignments = $user->assignments;
            } elseif ($targetMaster && ($message = $this->validateMasterAssignments($assignments)) !== null) {
                $errors[$assignmentsErrorKey] = $message;
                $assignments = $user->assignments;
            } elseif ($targetPlatform && ($message = $this->validatePlatformAssignments($assignments)) !== null) {
                $errors[$assignmentsErrorKey] = $message;
                $assignments = $user->assignments;
            } elseif ($targetIsMaster && $user->active && !$targetMaster && $this->users->countActiveWithRole(Roles::MASTER) <= 1) {
                $errors[$assignmentsErrorKey] = 'At least one active master administrator is required.';
                $assignments = $user->assignments;
            }
        }

        $accountType = $user->accountType;
        if (array_key_exists('accountType', $input)) {
            $candidateType = strtolower(trim((string) $input['accountType']));
            if (!in_array($candidateType, ['person', 'service'], true)) {
                $errors['accountType'] = 'Select a valid account type.';
            } else {
                $accountType = $candidateType;
            }
        }
        if ($accountType === 'service') {
            $apiOnly = true;
        } elseif (array_key_exists('apiOnly', $input) || array_key_exists('apiKeyOnly', $input)) {
            $apiOnly = Input::bool($input['apiOnly'] ?? $input['apiKeyOnly'], $user->apiOnly);
        } elseif ($user->accountType === 'service') {
            $apiOnly = false;
        } else {
            $apiOnly = $user->apiOnly;
        }
        if ($targetGlobal) {
            if ($accountType !== 'person') {
                $errors['accountType'] = 'Platform and master administrators must be interactive person accounts.';
            }
            if ($apiOnly) {
                $errors['apiOnly'] = 'Platform and master administrators cannot be API-key-only accounts.';
            }
            $accountType = 'person';
            $apiOnly = false;
        }

        if ($targetGlobal) {
            $source = ['authSource' => 'local', 'externalId' => null, 'directoryId' => null];
        } elseif ($this->directoryManager !== null) {
            $source = $this->directoryManager->resolveSource($ctx, $input, $user, $assignments, $errors);
        } else {
            $source = ['authSource' => $user->authSource, 'externalId' => $user->externalId, 'directoryId' => $user->directoryId];
        }
        $authSource = $source['authSource'];
        $externalId = $source['externalId'];
        $directoryId = $source['directoryId'];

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

        $groupIds = $targetGlobal ? [] : $user->groupIds;
        if (Input::has($input, 'groupIds')) {
            if ($targetGlobal) {
                if (Input::stringList($input['groupIds'] ?? []) !== []) {
                    $errors['groupIds'] = 'Platform and master administrators are control-plane accounts and cannot belong to tenant support groups.';
                }
            } else {
                $groupIds = $this->validGroupIds($input['groupIds'] ?? [], $ctx->tenant->id, $errors, 'groupIds');
            }
        }

        $passwordHash = $user->passwordHash;
        $passwordProvided = array_key_exists('password', $input) && is_string($input['password']) && $input['password'] !== '';
        if ($apiOnly) {
            if ($passwordProvided) {
                $errors['password'] = 'API-key-only / service accounts cannot have an interactive password.';
            }
            $passwordHash = '';
        } elseif ($authSource === 'ldap' || $authSource === 'oidc') {
            if ($passwordProvided) {
                $errors['password'] = $authSource === 'oidc'
                    ? 'OIDC single sign-on users authenticate through the identity provider, not a local password.'
                    : 'LDAP / Active Directory users authenticate against the directory, not a local password.';
            }
            $passwordHash = '';
        } else {
            if ($passwordProvided) {
                $problem = Input::passwordProblem($input['password']);
                if ($problem !== null) {
                    $errors['password'] = $problem;
                } else {
                    $passwordHash = password_hash($input['password'], PASSWORD_DEFAULT);
                }
            } elseif ($passwordHash === '') {
                $errors['password'] = 'Interactive local accounts require a password.';
            }
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $user->name = $name;
        $user->email = $email;
        $user->title = $title;
        $user->phone = $phone !== '' ? $phone : null;
        $user->location = $location !== '' ? $location : null;
        $user->assignments = $assignments;
        $user->roles = array_values(array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $assignments)));
        $user->groupIds = $groupIds;
        $user->active = $active;
        $user->passwordHash = $passwordHash;
        $user->authSource = $authSource;
        $user->externalId = $externalId;
        $user->directoryId = $directoryId;
        $user->tenantId = $targetGlobal ? null : $user->tenantId;
        $user->groupIds = $targetGlobal ? [] : $groupIds;
        $user->accountType = $accountType;
        $user->apiOnly = $apiOnly;
        $user->updatedAt = Dates::now();
        $this->users->save($user);
        if ($user->tenantId !== null) {
            $this->invalidateTeamRelations($user->tenantId, $user);
        }
        return $user;
    }

    private function invalidateTeamRelations(string $tenantId, UserDTO $user): void
    {
        $dependencies = ['principal:' . $user->id];
        foreach ($user->groupIds as $groupId) {
            $dependencies[] = 'team:' . $groupId;
        }
        $this->relations?->invalidate($tenantId, $dependencies, ['membership', 'teams'], 'user.membership_updated');
    }

    /** Deactivate rather than delete so incident history and audit trails stay intact. */
    public function deactivate(AuthContextDTO $ctx, string $id): UserDTO
    {
        return $this->update($ctx, $id, ['active' => false]);
    }

    public function requireManage(AuthContextDTO $ctx): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_user', 'manage', CorePolicies::userObject(['id' => 'area', 'tenantId' => $ctx->tenant->id]))
            : $ctx->can('core:admin.users');
        if ($allowed && $ctx->can('core:delegated.users') && !$ctx->isMasterAdmin() && !$ctx->tenantCan('core:admin.users')) {
            $allowed = CorePolicies::hasDelegatedArea($ctx, 'users', 'core:delegated.users');
        }
        if (!$allowed) {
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
        if ($user === null || !$this->canAccessUserForToken($ctx, $user)) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        if ($user->id !== $ctx->user->id) {
            $this->requireManage($ctx);
            if (($user->hasRole(Roles::MASTER) || $user->hasRole(Roles::TENANT_ADMIN)) && !$this->canManagePrivileged($ctx)) {
                throw HttpException::forbidden('Only master administrators can manage tokens for administrative accounts.');
            }
            if ($user->hasRole('core:delegated_admin') && !$this->canManagePrivileged($ctx) && !$ctx->tenantCan('core:admin.users')) {
                throw HttpException::forbidden('Only tenant administrators can manage tokens for delegated administrators.');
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
            $rolePermissions = $this->permissionsForRoles($user->roles);
            foreach ($abilities as $ability) {
                if (!in_array('*', $rolePermissions, true) && !in_array($ability, $rolePermissions, true)) {
                    $errors['type'] = sprintf(
                        'This user\'s roles do not grant the %s capability required by the selected token type.',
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
        if ($user === null || !$this->canAccessUserForToken($ctx, $user)) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        if ($user->id !== $ctx->user->id) {
            $this->requireManage($ctx);
            if (($user->hasRole(Roles::MASTER) || $user->hasRole(Roles::TENANT_ADMIN)) && !$this->canManagePrivileged($ctx)) {
                throw HttpException::forbidden('Only master administrators can manage tokens for administrative accounts.');
            }
            if ($user->hasRole('core:delegated_admin') && !$this->canManagePrivileged($ctx) && !$ctx->tenantCan('core:admin.users')) {
                throw HttpException::forbidden('Only tenant administrators can manage tokens for delegated administrators.');
            }
        }
        return $user->apiTokens;
    }

    public function revokeApiToken(AuthContextDTO $ctx, string $userId, string $tokenId): UserDTO
    {
        $user = $this->users->findById($userId);
        if ($user === null || !$this->canAccessUserForToken($ctx, $user)) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        if ($user->id !== $ctx->user->id) {
            $this->requireManage($ctx);
            if (($user->hasRole(Roles::MASTER) || $user->hasRole(Roles::TENANT_ADMIN)) && !$this->canManagePrivileged($ctx)) {
                throw HttpException::forbidden('Only master administrators can manage tokens for administrative accounts.');
            }
            if ($user->hasRole('core:delegated_admin') && !$this->canManagePrivileged($ctx) && !$ctx->tenantCan('core:admin.users')) {
                throw HttpException::forbidden('Only tenant administrators can manage tokens for delegated administrators.');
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
        if ($this->rolePacks !== null) {
            foreach ($this->rolePacks->roleDefinitions() as $roleId => $role) {
                if (($role->metadata['assignable'] ?? true) !== false && !in_array($roleId, $validRoles, true)) {
                    $validRoles[] = $roleId;
                }
            }
        }
        $validGroups = [];
        $activeTeams = [];
        foreach ($this->groups->forTenant($ctx->tenant->id) as $group) {
            $validGroups[$group->id] = true;
            if ($group->active) {
                $activeTeams[$group->id] = true;
            }
        }
        $existingAssignmentKeys = [];
        foreach (($existing?->assignments ?? []) as $existingAssignment) {
            $existingAssignmentKeys[$existingAssignment->key()] = true;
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
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_GLOBAL && $assignment->role !== Roles::MASTER) {
                $errors[$field] = 'Only the master administrator role can have global scope above tenants.';
                return [];
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PLATFORM
                && $assignment->role !== Roles::PLATFORM_ADMIN
                && !$this->isPlatformScopedRole($assignment->role)) {
                $errors[$field] = 'Only the platform administrator role or declared platform-scoped app roles can have platform scope.';
                return [];
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS && $assignment->role !== Roles::TENANT_ADMIN) {
                $errors[$field] = 'Only the tenant administrator role can have an all-tenants grant.';
                return [];
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT && $assignment->scopeId !== null
                && preg_match('/^[A-Za-z0-9_-]{1,80}$/', $assignment->scopeId) !== 1) {
                $errors[$field] = 'Select a valid tenant scope identifier.';
                return [];
            }
            if ($assignment->role === 'core:delegated_admin' && $assignment->scopeType !== RoleAssignmentDTO::SCOPE_ADMIN_AREA) {
                $errors[$field] = 'Delegated administrator assignments require an administration area scope.';
                return [];
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ADMIN_AREA) {
                $areaIds = [];
                $delegated = $this->config->get('delegatedAdministration', []);
                foreach (is_array($delegated) && is_array($delegated['areas'] ?? null) ? $delegated['areas'] : [] as $areaRow) {
                    if (is_array($areaRow) && is_string($areaRow['id'] ?? null)) {
                        $areaIds[] = $areaRow['id'];
                    }
                }
                if ($assignment->role !== 'core:delegated_admin' || !in_array($assignment->scopeId, $areaIds, true)) {
                    $errors[$field] = 'Delegated administrator assignments require a valid administration area scope.';
                    return [];
                }
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_QUEUE && !isset($validGroups[$assignment->scopeId ?? ''])) {
                $errors[$field] = 'One or more scoped support queues do not exist in this tenant.';
                return [];
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TEAM) {
                $teamId = $assignment->scopeId ?? '';
                if ($teamId === '' || (!isset($activeTeams[$teamId]) && !isset($existingAssignmentKeys[$assignment->key()]))) {
                    $errors[$field] = 'One or more scoped teams do not exist or are inactive in this tenant.';
                    return [];
                }
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_CI && !isset($validAssets[$assignment->scopeId ?? ''])) {
                $errors[$field] = 'One or more scoped configuration items do not exist in this tenant.';
                return [];
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT
                && ($this->projectReferences === null || $assignment->scopeId === null || !$this->projectReferences->projectExists($ctx->tenant->id, $assignment->scopeId))) {
                $errors[$field] = 'One or more scoped projects do not exist in this tenant.';
                return [];
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_DRAWER
                && ($this->drawerReferences === null || $assignment->scopeId === null || !$this->drawerReferences->drawerExists($ctx->tenant->id, $assignment->scopeId))) {
                $errors[$field] = 'One or more scoped drawers do not exist in this tenant.';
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
        $privileged = [Roles::MASTER, Roles::PLATFORM_ADMIN, Roles::TENANT_ADMIN];
        $nextRoles = array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $next));
        $currentRoles = array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $current));
        $canPrivileged = $this->canManagePrivileged($ctx);
        if ($this->authorization !== null && !$canPrivileged) {
            $allowed = $this->authorization->can($ctx, 'core_role_assignment', 'assign', CorePolicies::userObject(['id' => (string) $ctx->user->id, 'tenantId' => $ctx->tenant->id]));
            if (!$allowed) {
                $errors[$field] = 'You do not have permission to assign roles.';
                return;
            }
        }

        if (in_array('core:delegated_admin', $nextRoles, true) && !in_array('core:delegated_admin', $currentRoles, true)
            && !$ctx->isMasterAdmin() && !$ctx->tenantCan('core:admin.users')) {
            throw HttpException::forbidden('Only tenant administrators can delegate administrative areas.');
        }
        foreach (array_merge($privileged, $this->platformScopedRoleIds()) as $role) {
            $had = in_array($role, $currentRoles, true);
            $has = in_array($role, $nextRoles, true);
            if (!$canPrivileged && ($had || $has) && $had !== $has) {
                $errors[$field] = sprintf('Only platform administrators can grant or revoke the %s role.', $this->config->roleLabel($role));
                return;
            }
            if (!$canPrivileged && $has && !$had) {
                $errors[$field] = sprintf('Only platform administrators can grant the %s role.', $this->config->roleLabel($role));
                return;
            }
        }
        if (!$canPrivileged) {
            foreach (array_merge($privileged, $this->platformScopedRoleIds()) as $role) {
                if (in_array($role, $nextRoles, true) && !in_array($role, $currentRoles, true)) {
                    $errors[$field] = sprintf('Only platform administrators can grant the %s role.', $this->config->roleLabel($role));
                    return;
                }
            }
        }
    }

    private function canAccessUserForToken(AuthContextDTO $ctx, UserDTO $user): bool
    {
        if ($user->hasRole(Roles::MASTER) || $user->hasRole(Roles::PLATFORM_ADMIN)) {
            return $this->canManagePrivileged($ctx);
        }
        return $user->tenantId !== null && $user->tenantId === $ctx->tenant->id;
    }

    /** @param RoleAssignmentDTO[] $assignments */
    private function validateMasterAssignments(array $assignments): ?string
    {
        if (count($assignments) !== 1 || $assignments[0]->role !== Roles::MASTER) {
            return 'Master administrators are global accounts above tenants and cannot hold tenant roles or scopes.';
        }
        return null;
    }

    /** @param RoleAssignmentDTO[] $assignments */
    private function validatePlatformAssignments(array $assignments): ?string
    {
        $hasPlatform = false;
        foreach ($assignments as $assignment) {
            if ($assignment->role === Roles::PLATFORM_ADMIN) {
                if ($assignment->scopeType !== RoleAssignmentDTO::SCOPE_PLATFORM) {
                    return 'Platform administrators must use platform scope.';
                }
                $hasPlatform = true;
                continue;
            }
            if ($assignment->role === Roles::TENANT_ADMIN) {
                if (!in_array($assignment->scopeType, [RoleAssignmentDTO::SCOPE_TENANT, RoleAssignmentDTO::SCOPE_ALL_TENANTS], true)) {
                    return 'Tenant administrator grants on a platform principal must use tenant or all_tenants scope.';
                }
                continue;
            }
            return 'Platform principals may only hold platform_administrator and tenant_administrator assignments.';
        }
        return $hasPlatform ? null : 'Platform principals require the platform administrator role.';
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

    private function validEmail(array $input, ?UserDTO $existing, array &$errors, ?string $tenantId = null): string
    {
        $email = Input::has($input, 'email') || $existing === null
            ? strtolower(Input::str($input, 'email', '') ?? '')
            : $existing->email;
        if (!Input::isEmail($email)) {
            $errors['email'] = 'Enter a valid email address.';
            return $email;
        }
        foreach ($this->users->findAllByEmail($email) as $owner) {
            if ($owner->id === $existing?->id) {
                continue;
            }
            // Emails are unique inside a tenant only; duplicate emails across
            // tenants are valid and resolved by tenant-aware login. Global
            // master accounts still cannot share their email with any account.
            if ($owner->tenantId === null || $tenantId === null || $owner->tenantId === $tenantId) {
                $errors['email'] = 'This email address is already registered in this tenant.';
                break;
            }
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

    /**
     * Search active tenant users for requester/contact autocomplete.
     *
     * @return array<int, array<string, mixed>>
     */
    public function lookupContacts(AuthContextDTO $ctx, string $query): array
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_user', 'lookup')
            : ($ctx->isMasterAdmin() || $ctx->canAny([
                'app:tiny_tickets:tickets.createOnBehalf', 'app:tiny_tickets:service_requests.createOnBehalf', 'app:tiny_tickets:tickets.update',
                'core:admin.users', 'core:admin.groups', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:problems.viewAll',
                'app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:assets.view',
            ]));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to search tenant contacts.');
        }
        $q = mb_strtolower(trim($query));
        $byEmail = [];
        $out = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            if (!$user->active) {
                continue;
            }
            $hay = mb_strtolower(implode(' ', [$user->name, $user->email, $user->title, (string) $user->phone, (string) $user->location]));
            if ($q !== '' && !str_contains($hay, $q)) {
                continue;
            }
            $email = strtolower($user->email);
            $row = [
                'id' => $user->id,
                'contactId' => null,
                'name' => $user->name,
                'email' => $user->email,
                'title' => $user->title,
                'phone' => $user->phone,
                'location' => $user->location,
            ];
            $byEmail[$email] = count($out);
            $out[] = $row;
        }
        if ($this->customers !== null) {
            foreach ($this->customers->lookupContacts($ctx->tenant->id, $query, 20) as $contact) {
                $email = strtolower((string) ($contact['email'] ?? ''));
                if ($email === '') {
                    continue;
                }
                if (isset($byEmail[$email])) {
                    $index = $byEmail[$email];
                    $out[$index]['contactId'] = $contact['contactId'] ?? null;
                    $out[$index]['organisationName'] = $contact['organisationName'] ?? null;
                    if (($out[$index]['phone'] ?? null) === null && ($contact['phone'] ?? null) !== null) {
                        $out[$index]['phone'] = $contact['phone'];
                    }
                    if (($out[$index]['location'] ?? null) === null && ($contact['location'] ?? null) !== null) {
                        $out[$index]['location'] = $contact['location'];
                    }
                    continue;
                }
                if (count($out) >= 20) {
                    break;
                }
                $byEmail[$email] = count($out);
                $out[] = [
                    'id' => (string) ($contact['userId'] ?? ''),
                    'contactId' => $contact['contactId'] ?? null,
                    'name' => $contact['name'] ?? '',
                    'email' => $email,
                    'title' => $contact['title'] ?? '',
                    'phone' => $contact['phone'] ?? null,
                    'location' => $contact['location'] ?? null,
                    'organisationName' => $contact['organisationName'] ?? null,
                    'source' => $contact['source'] ?? 'manual',
                ];
            }
        }
        // LDAP/AD tree-scope suggestions: not imported until selected/logged;
        // the ticket/service-request create flow lazily provisions the chosen user.
        if ($q !== '' && $this->directoryService !== null && $this->directoryManager !== null) {
            $directory = $this->directoryService->find($ctx->tenant->id);
            if ($directory !== null && $directory->enabled && $directory->autoProvision) {
                try {
                    foreach ($this->directoryManager->lookup($ctx, $query) as $entry) {
                        $email = strtolower((string) ($entry['email'] ?? ''));
                        if ($email === '' || isset($byEmail[$email])) {
                            continue;
                        }
                        if (count($out) >= 20) {
                            break;
                        }
                        $byEmail[$email] = count($out);
                        $out[] = [
                            'id' => '',
                            'contactId' => null,
                            'name' => (string) ($entry['name'] ?? ''),
                            'email' => $email,
                            'title' => (string) ($entry['title'] ?? ''),
                            'phone' => ($entry['phone'] ?? '') !== '' ? (string) $entry['phone'] : null,
                            'location' => ($entry['location'] ?? '') !== '' ? (string) $entry['location'] : null,
                            'organisationName' => ($entry['organisation'] ?? '') !== '' ? (string) $entry['organisation'] : null,
                            'source' => 'ldap-directory',
                            'dn' => $entry['dn'] ?? null,
                            'directory' => true,
                        ];
                    }
                } catch (\Throwable $e) {
                    // Directory suggestions are best-effort; local contacts still work.
                }
            }
        }
        return array_slice($out, 0, 20);
    }

    /** Contact details for a tenant user, visible to authenticated tenant members. */
    public function contact(AuthContextDTO $ctx, string $id): UserDTO
    {
        $user = $this->users->findById($id);
        if ($user === null || $user->tenantId === null || $user->tenantId !== $ctx->tenant->id) {
            throw HttpException::notFound('Contact not found.', 'contact_not_found');
        }
        return $user;
    }
}
