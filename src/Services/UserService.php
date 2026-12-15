<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * User administration backed by the secrets.json user repository.
 *
 * Safety rules:
 *  - Only master administrators can grant, edit or revoke the master_admin role.
 *  - Nobody can change their own role or deactivate themselves.
 *  - The last active master administrator cannot be demoted or deactivated.
 *  - Passwords are always stored as password_hash() digests and never returned.
 */
final class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly ItsmConfig $config,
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

        $roleField = 'roles';
        $roles = $this->resolveRoles($input, null, $errors, $roleField);
        if ($roles !== [] && in_array('master_admin', $roles, true) && !$ctx->isMasterAdmin()) {
            $errors[$roleField] = 'Only master administrators can grant the master administrator role.';
        }

        $groupIds = $this->validGroupIds($input['groupIds'] ?? [], $ctx->tenant->id, $errors, 'groupIds');

        $password = (string) ($input['password'] ?? '');
        $problem = Input::passwordProblem($password);
        if ($problem !== null) {
            $errors['password'] = $problem;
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
            passwordHash: password_hash($password, PASSWORD_DEFAULT),
            roles: $roles,
            groupIds: $groupIds,
            active: $active,
            createdAt: $now,
            updatedAt: $now,
            lastLoginAt: null,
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
        $targetIsMaster = $user->hasRole('master_admin');
        if ($targetIsMaster && !$ctx->isMasterAdmin()) {
            throw HttpException::forbidden('Only master administrators can edit a master administrator.');
        }

        $errors = [];
        $name = $this->validName($input, $user, $errors);
        $email = $this->validEmail($input, $user, $errors);
        $title = Input::has($input, 'title') ? (Input::str($input, 'title', '') ?? '') : $user->title;
        if (mb_strlen($title) > 100) {
            $errors['title'] = 'Job title must be 100 characters or fewer.';
        }

        $roleField = 'role';
        $roles = $this->resolveRoles($input, $user, $errors, $roleField);
        $roleErrorKey = $roleField ?? 'roles';
        if (isset($errors[$roleErrorKey])) {
            $roles = $user->roles;
        } elseif (!$this->rolesEqual($roles, $user->roles)) {
            $hadMaster = $user->hasRole('master_admin');
            $hasMaster = in_array('master_admin', $roles, true);
            if ($isSelf) {
                $errors[$roleErrorKey] = 'You cannot change your own roles.';
                $roles = $user->roles;
            } elseif ($hadMaster !== $hasMaster && !$ctx->isMasterAdmin()) {
                $errors[$roleErrorKey] = 'Only master administrators can grant or revoke the master administrator role.';
                $roles = $user->roles;
            } elseif ($hadMaster && !$hasMaster && $user->active && $this->users->countActiveWithRole('master_admin') <= 1) {
                $errors[$roleErrorKey] = 'At least one active master administrator is required.';
                $roles = $user->roles;
            }
        }

        $active = $user->active;
        if (Input::has($input, 'active')) {
            $candidate = Input::bool($input['active'], $user->active);
            if ($candidate !== $active) {
                $remainsMaster = in_array('master_admin', $roles, true);
                if ($isSelf && !$candidate) {
                    $errors['active'] = 'You cannot deactivate your own account.';
                } elseif (!$candidate && $targetIsMaster && $remainsMaster && $this->users->countActiveWithRole('master_admin') <= 1) {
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
            $problem = Input::passwordProblem($input['password']);
            if ($problem !== null) {
                $errors['password'] = $problem;
            } else {
                $passwordHash = password_hash($input['password'], PASSWORD_DEFAULT);
            }
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $user->name = $name;
        $user->email = $email;
        $user->title = $title;
        $user->roles = $roles;
        $user->groupIds = $groupIds;
        $user->active = $active;
        $user->passwordHash = $passwordHash;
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
     * Resolve one or more roles from either the modern `roles` array or the
     * legacy single `role` field. Keeps error keys compatible with both forms.
     *
     * @return string[]
     */
    private function resolveRoles(array $input, ?UserDTO $existing, array &$errors, ?string &$field = null): array
    {
        if (array_key_exists('roles', $input)) {
            $field = 'roles';
            $raw = Input::stringList($input['roles']);
        } elseif (array_key_exists('role', $input)) {
            $field = 'role';
            $raw = Input::stringList([$input['role']]);
        } else {
            if ($existing !== null) {
                return array_values($existing->roles);
            }
            $field = 'roles';
            $errors['roles'] = 'Select at least one role.';
            return [];
        }

        if ($raw === []) {
            $errors[$field] = $field === 'roles' ? 'Select at least one role.' : 'Select a valid role.';
            return [];
        }

        $valid = $this->config->roleIds();
        $roles = [];
        foreach ($raw as $role) {
            if (!in_array($role, $valid, true)) {
                $errors[$field] = $field === 'roles' ? 'One or more selected roles are invalid.' : 'Select a valid role.';
                return [];
            }
            if (!in_array($role, $roles, true)) {
                $roles[] = $role;
            }
        }
        return $roles;
    }

    /** @param string[] $a @param string[] $b */
    private function rolesEqual(array $a, array $b): bool
    {
        $left = array_values(array_unique($a));
        $right = array_values(array_unique($b));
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
