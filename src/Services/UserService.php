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

        $role = Input::str($input, 'role', '') ?? '';
        if (!in_array($role, $this->config->roleIds(), true)) {
            $errors['role'] = 'Select a valid role.';
        } elseif ($role === 'master_admin' && !$ctx->isMasterAdmin()) {
            $errors['role'] = 'Only master administrators can grant the master administrator role.';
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
            roles: [$role],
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

        $role = $user->primaryRole();
        if (Input::has($input, 'role')) {
            $candidate = Input::str($input, 'role', '') ?? '';
            if (!in_array($candidate, $this->config->roleIds(), true)) {
                $errors['role'] = 'Select a valid role.';
            } elseif ($candidate !== $role) {
                if ($isSelf) {
                    $errors['role'] = 'You cannot change your own role.';
                } elseif ($candidate === 'master_admin' || $targetIsMaster) {
                    if (!$ctx->isMasterAdmin()) {
                        $errors['role'] = 'Only master administrators can grant or revoke the master administrator role.';
                    } elseif ($targetIsMaster && $user->active && $this->users->countActiveWithRole('master_admin') <= 1) {
                        $errors['role'] = 'At least one active master administrator is required.';
                    } else {
                        $role = $candidate;
                    }
                } else {
                    $role = $candidate;
                }
            }
        }

        $active = $user->active;
        if (Input::has($input, 'active')) {
            $candidate = Input::bool($input['active'], $user->active);
            if ($candidate !== $active) {
                if ($isSelf && !$candidate) {
                    $errors['active'] = 'You cannot deactivate your own account.';
                } elseif (!$candidate && $targetIsMaster && $role === 'master_admin' && $this->users->countActiveWithRole('master_admin') <= 1) {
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
        $user->roles = [$role];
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
