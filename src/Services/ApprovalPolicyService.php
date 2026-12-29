<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * Shared self-approval policy:
 *  - four-eyes when another active human user can perform the same approval on the record;
 *  - when the actor is the sole eligible approver, self-approval is allowed and audited;
 *  - a tenant with strict four-eyes enabled always blocks self-approval.
 *
 * Service accounts, API-only accounts, inactive users and global master
 * administrators are never counted as tenant peers.
 */
final class ApprovalPolicyService
{
    private ?RolePackRegistry $rolePacks = null;

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ItsmConfig $config,
    ) {
    }

    public function setRolePackRegistry(?RolePackRegistry $rolePacks): void
    {
        $this->rolePacks = $rolePacks;
    }

    /**
     * Evaluate whether the actor may decide their own submission.
     *
     * @param array<string, string[]> $scopes scope type => ids (ci, queue, project, drawer)
     * @param callable(UserDTO): bool|null $extraEligibility additional rule for bespoke approvers
     * @return array{self:bool,allowed:bool,blocked:bool,soleApprover:bool,strict:bool,peerCount:int}
     */
    public function verdict(
        AuthContextDTO $ctx,
        bool $isSelf,
        string $permission = '',
        array $scopes = [],
        ?callable $extraEligibility = null,
    ): array {
        $strict = (bool) ($ctx->tenant->strictFourEyes ?? false);
        if (!$isSelf) {
            return [
                'self' => false,
                'allowed' => true,
                'blocked' => false,
                'soleApprover' => false,
                'strict' => $strict,
                'peerCount' => 0,
            ];
        }
        $peerCount = count($this->otherEligibleUsers($ctx, $permission, $scopes, $extraEligibility));
        $blocked = $strict || $peerCount > 0;
        return [
            'self' => true,
            'allowed' => !$blocked,
            'blocked' => $blocked,
            'soleApprover' => !$strict && $peerCount === 0,
            'strict' => $strict,
            'peerCount' => $peerCount,
        ];
    }

    /**
     * @param array<string, string[]> $scopes
     * @param callable(UserDTO): bool|null $extraEligibility
     * @return UserDTO[]
     */
    public function otherEligibleUsers(
        AuthContextDTO $ctx,
        string $permission = '',
        array $scopes = [],
        ?callable $extraEligibility = null,
    ): array {
        $out = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            if ($user->id === $ctx->user->id || !$this->isHumanApprover($user)) {
                continue;
            }
            if ($permission !== '' && !$this->userAllows($user, $permission, $scopes)) {
                continue;
            }
            if ($extraEligibility !== null && !$extraEligibility($user)) {
                continue;
            }
            $out[] = $user;
        }
        return $out;
    }

    public function isHumanApprover(UserDTO $user): bool
    {
        return $user->active
            && $user->accountType !== 'service'
            && !$user->apiOnly
            && !$user->hasRole(Roles::MASTER);
    }

    /** @param array<string, string[]> $scopes */
    public function userAllows(UserDTO $user, string $permission, array $scopes = []): bool
    {
        foreach ($user->assignments as $assignment) {
            if (!$this->roleAllows($assignment->role, $permission)) {
                continue;
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT || $assignment->scopeType === RoleAssignmentDTO::SCOPE_GLOBAL) {
                return true;
            }
            $ids = $scopes[$assignment->scopeType] ?? [];
            if ($assignment->scopeId !== null && in_array($assignment->scopeId, $ids, true)) {
                return true;
            }
        }
        return false;
    }

    private function roleAllows(string $role, string $permission): bool
    {
        $permissions = $this->config->permissionsForRole($role);
        if ($this->rolePacks !== null) {
            $definition = $this->rolePacks->role($role);
            if ($definition !== null) {
                foreach (array_merge($definition->capabilities, is_array($definition->metadata['authContextPermissions'] ?? null) ? $definition->metadata['authContextPermissions'] : []) as $capability) {
                    if (is_string($capability) && trim($capability) !== '' && !in_array(trim($capability), $permissions, true)) {
                        $permissions[] = trim($capability);
                    }
                }
            }
        }
        return in_array('*', $permissions, true) || in_array($permission, $permissions, true);
    }
}
