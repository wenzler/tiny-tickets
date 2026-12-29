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
     * @param array<string,GroupDTO> $tenantGroups all groups in the group's tenant
     * @return array<string, mixed>
     */
    public function toApi(GroupDTO $group, array $tenantUsers = [], array $tenantGroups = []): array
    {
        $usersById = [];
        foreach ($tenantUsers as $user) {
            if ($user instanceof UserDTO) {
                $usersById[$user->id] = $user;
            }
        }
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
            ];
        }
        usort($members, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        $activeMemberCount = count(array_filter($members, static fn (array $m): bool => $m['active']));

        $managerRows = [];
        foreach ($group->managerIds as $managerId) {
            $user = $usersById[$managerId] ?? null;
            $managerRows[] = $user !== null
                ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'active' => $user->active]
                : ['id' => $managerId, 'name' => $managerId, 'email' => null, 'active' => false];
        }
        $deputyRows = [];
        foreach ($group->deputyIds as $deputyId) {
            $user = $usersById[$deputyId] ?? null;
            $deputyRows[] = $user !== null
                ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'active' => $user->active]
                : ['id' => $deputyId, 'name' => $deputyId, 'email' => null, 'active' => false];
        }
        $children = [];
        foreach ($tenantGroups as $candidate) {
            if ($candidate->parentId === $group->id) {
                $children[] = $candidate->id;
            }
        }
        sort($children, SORT_STRING);
        $parent = $group->parentId !== null ? ($tenantGroups[$group->parentId] ?? null) : null;

        return [
            'id' => $group->id,
            'tenantId' => $group->tenantId,
            'name' => $group->name,
            'code' => $group->code,
            'description' => $group->description,
            'email' => $group->email,
            'routingStrategy' => $group->routingStrategy,
            'routingCursor' => $group->routingCursor,
            'active' => $group->active,
            'kind' => $group->kind,
            'kindLabel' => $this->kindLabel($group->kind),
            'parentId' => $group->parentId,
            'parentName' => $parent?->name,
            'childTeamIds' => $children,
            'managerIds' => $group->managerIds,
            'deputyIds' => $group->deputyIds,
            'managers' => $managerRows,
            'deputies' => $deputyRows,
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
            'kind' => $group->kind,
            'kindLabel' => $this->kindLabel($group->kind),
            'parentId' => $group->parentId,
            'routingStrategy' => $group->routingStrategy,
            'memberCount' => $memberCount,
        ];
    }

    private function kindLabel(string $kind): string
    {
        $base = $this->config->get('optionLists', [])['team_kinds']['base'] ?? [];
        foreach (is_array($base) ? $base : [] as $option) {
            if (is_array($option) && (string) ($option['id'] ?? '') === $kind) {
                return (string) ($option['label'] ?? $kind);
            }
        }
        return $kind;
    }
}
