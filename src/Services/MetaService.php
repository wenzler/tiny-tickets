<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Transformers\GroupTransformer;

/**
 * Builds the metadata document the single-page UI needs after sign-in:
 * the data-driven ITSM definitions plus the support groups and assignable
 * users visible to the current actor. Requesters receive no staff directory.
 */
final class MetaService
{
    public function __construct(
        private readonly ItsmConfig $config,
        private readonly GroupRepositoryInterface $groups,
        private readonly UserRepositoryInterface $users,
        private readonly GroupTransformer $groupTransformer,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(AuthContextDTO $ctx): array
    {
        $meta = $this->config->all();
        $tenantId = $ctx->tenant->id;
        $canSeeGroups = $ctx->can('tickets.update') || $ctx->can('admin.groups');
        $canAssign = $ctx->can('tickets.assign') || $ctx->can('tickets.update');

        $groups = [];
        $tenantUsers = $this->users->forTenant($tenantId);
        if ($canSeeGroups) {
            foreach ($this->groups->forTenant($tenantId) as $group) {
                $count = 0;
                foreach ($tenantUsers as $user) {
                    if (!$user->active || !$user->isMemberOf($group->id)) {
                        continue;
                    }
                    $permissions = $this->config->permissionsForRoles($user->roles);
                    if (in_array('*', $permissions, true) || in_array('tickets.update', $permissions, true)) {
                        $count++;
                    }
                }
                $groups[] = $this->groupTransformer->toOption($group, $count);
            }
        }
        $meta['groups'] = $groups;

        $assignable = [];
        if ($canAssign) {
            foreach ($tenantUsers as $user) {
                $permissions = $this->config->permissionsForRoles($user->roles);
                if (!in_array('*', $permissions, true) && !in_array('tickets.update', $permissions, true)) {
                    continue;
                }
                $assignable[] = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'active' => $user->active,
                    'groupIds' => array_values($user->groupIds),
                    'role' => $user->primaryRole(),
                    'roleLabel' => $this->config->roleLabel($user->primaryRole()),
                ];
            }
            usort($assignable, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        }
        $meta['assignableUsers'] = $assignable;

        return $meta;
    }
}
