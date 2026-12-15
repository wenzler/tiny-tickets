<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\ItsmConfig;

/**
 * API transformer for users. It deliberately omits passwordHash so secrets
 * never leave the backend.
 */
final class UserTransformer
{
    public function __construct(private readonly ItsmConfig $config)
    {
    }

    /**
     * @param array<string, GroupDTO> $groupsById
     * @return array<string, mixed>
     */
    public function toApi(UserDTO $user, array $groupsById = []): array
    {
        $groups = [];
        foreach ($user->groupIds as $groupId) {
            if (isset($groupsById[$groupId])) {
                $groups[] = [
                    'id' => $groupId,
                    'name' => $groupsById[$groupId]->name,
                    'code' => $groupsById[$groupId]->code,
                    'active' => $groupsById[$groupId]->active,
                ];
            }
        }

        $role = $user->primaryRole();
        return [
            'id' => $user->id,
            'tenantId' => $user->tenantId,
            'name' => $user->name,
            'email' => $user->email,
            'title' => $user->title,
            'role' => $role,
            'roleLabel' => $this->config->roleLabel($role),
            'roleColor' => $this->config->roleColor($role),
            'roles' => array_values($user->roles),
            'roleLabels' => array_map(fn (string $r): string => $this->config->roleLabel($r), $user->roles),
            'groupIds' => array_values($user->groupIds),
            'groups' => $groups,
            'active' => $user->active,
            'createdAt' => $user->createdAt,
            'updatedAt' => $user->updatedAt,
            'lastLoginAt' => $user->lastLoginAt,
        ];
    }
}
