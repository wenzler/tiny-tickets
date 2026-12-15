<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\ItsmConfig;

final class GroupTransformer
{
    public function __construct(private readonly ItsmConfig $config)
    {
    }

    /**
     * @param UserDTO[] $tenantUsers all users in the group's tenant
     * @return array<string, mixed>
     */
    public function toApi(GroupDTO $group, array $tenantUsers = []): array
    {
        $members = [];
        foreach ($tenantUsers as $user) {
            if (!$user->isMemberOf($group->id)) {
                continue;
            }
            $members[] = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'active' => $user->active,
                'role' => $user->primaryRole(),
                'roleLabel' => $this->config->roleLabel($user->primaryRole()),
            ];
        }
        usort($members, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        $activeMemberCount = count(array_filter($members, static fn (array $m): bool => $m['active']));

        return [
            'id' => $group->id,
            'tenantId' => $group->tenantId,
            'name' => $group->name,
            'code' => $group->code,
            'description' => $group->description,
            'email' => $group->email,
            'routingStrategy' => $group->routingStrategy,
            'routingStrategyLabel' => $this->config->routingStrategyLabel($group->routingStrategy),
            'routingCursor' => $group->routingCursor,
            'active' => $group->active,
            'members' => $members,
            'memberCount' => count($members),
            'activeMemberCount' => $activeMemberCount,
            'createdAt' => $group->createdAt,
            'updatedAt' => $group->updatedAt,
        ];
    }

    /**
     * Lightweight option shape for meta/bootstrap and form selects.
     *
     * @return array<string, mixed>
     */
    public function toOption(GroupDTO $group, int $memberCount = 0): array
    {
        return [
            'id' => $group->id,
            'name' => $group->name,
            'code' => $group->code,
            'active' => $group->active,
            'routingStrategy' => $group->routingStrategy,
            'memberCount' => $memberCount,
        ];
    }
}
