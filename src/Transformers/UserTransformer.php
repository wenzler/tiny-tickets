<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\ApiTokenDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\ItsmConfig;

/**
 * API transformer for users. It deliberately omits password hashes and API
 * token hashes so secrets never leave the backend.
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
        $assignments = array_map(static function (RoleAssignmentDTO $a): array {
            return [
                'role' => $a->role,
                'scopeType' => $a->scopeType,
                'scopeId' => $a->scopeId,
            ];
        }, $user->assignments);

        $tokens = array_map(static fn (ApiTokenDTO $t): array => [
            'id' => $t->id,
            'name' => $t->name,
            'type' => $t->type,
            'abilities' => $t->abilities,
            'createdAt' => $t->createdAt,
            'lastUsedAt' => $t->lastUsedAt,
        ], $user->apiTokens);

        return [
            'id' => $user->id,
            'tenantId' => $user->tenantId,
            'name' => $user->name,
            'email' => $user->email,
            'title' => $user->title,
            'phone' => $user->phone,
            'location' => $user->location,
            'role' => $role,
            'roles' => array_values($user->roles),
            'assignments' => $assignments,
            'groupIds' => array_values($user->groupIds),
            'groups' => $groups,
            'authSource' => $user->authSource,
            'directoryGroupsCount' => count($user->directoryGroups),
            'directoryGroupsSyncedAt' => $user->directoryGroupsSyncedAt,
            'directoryGroupsSyncError' => $user->directoryGroupsSyncError,
            'accountType' => $user->accountType,
            'apiOnly' => $user->apiOnly,
            'active' => $user->active,
            'apiTokens' => $tokens,
            'createdAt' => $user->createdAt,
            'updatedAt' => $user->updatedAt,
            'lastLoginAt' => $user->lastLoginAt,
        ];
    }

    /**
     * Minimal contact-directory view for clickable people links.
     *
     * @param array<string, GroupDTO> $groupsById
     * @return array<string, mixed>
     */
    public function toContact(UserDTO $user, array $groupsById = []): array
    {
        $groups = [];
        foreach ($user->groupIds as $groupId) {
            if (isset($groupsById[$groupId])) {
                $groups[] = ['id' => $groupId, 'name' => $groupsById[$groupId]->name];
            }
        }
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'title' => $user->title,
            'phone' => $user->phone,
            'location' => $user->location,
            'active' => $user->active,
            'accountType' => $user->accountType,
            'authSource' => $user->authSource,
            'roles' => array_values($user->roles),
            'groups' => $groups,
        ];
    }
}
