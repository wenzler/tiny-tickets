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
        $assignments = array_map(static function (RoleAssignmentDTO $a) use ($groupsById): array {
            $scopeLabel = match ($a->scopeType) {
                RoleAssignmentDTO::SCOPE_GLOBAL => 'Global (above tenants)',
                RoleAssignmentDTO::SCOPE_TENANT => 'Tenant',
                RoleAssignmentDTO::SCOPE_QUEUE => $groupsById[$a->scopeId ?? '']->name ?? 'Support queue',
                RoleAssignmentDTO::SCOPE_CI => $a->scopeId ?? 'CI',
                RoleAssignmentDTO::SCOPE_PROJECT => 'Project ' . ($a->scopeId ?? ''),
                RoleAssignmentDTO::SCOPE_DRAWER => 'Drawer ' . ($a->scopeId ?? ''),
                default => $a->scopeType,
            };
            return [
                'role' => $a->role,
                'roleLabel' => '',
                'scopeType' => $a->scopeType,
                'scopeId' => $a->scopeId,
                'scopeLabel' => $scopeLabel,
            ];
        }, $user->assignments);
        foreach ($assignments as &$assignment) {
            $assignment['roleLabel'] = $this->config->roleLabel($assignment['role']);
        }
        unset($assignment);

        $tokens = array_map(static fn (ApiTokenDTO $t): array => [
            'id' => $t->id,
            'name' => $t->name,
            'type' => $t->type,
            'typeLabel' => ApiTokenDTO::typeLabel($t->type),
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
            'roleLabel' => $this->config->roleLabel($role),
            'roleColor' => $this->config->roleColor($role),
            'roles' => array_values($user->roles),
            'roleLabels' => array_map(fn (string $r): string => $this->config->roleLabel($r), $user->roles),
            'assignments' => $assignments,
            'groupIds' => array_values($user->groupIds),
            'groups' => $groups,
            'authSource' => $user->authSource,
            'authSourceLabel' => $user->authSource === 'ldap' ? 'LDAP / Active Directory' : 'Local account',
            'directoryGroupsCount' => count($user->directoryGroups),
            'directoryGroupsSyncedAt' => $user->directoryGroupsSyncedAt,
            'directoryGroupsSyncError' => $user->directoryGroupsSyncError,
            'accountType' => $user->accountType,
            'accountTypeLabel' => $user->accountType === 'service' ? 'Service account' : 'Person',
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
            'authSourceLabel' => $user->authSource === 'ldap' ? 'LDAP / Active Directory' : 'Local account',
            'roleLabel' => $this->config->roleLabel($user->primaryRole()),
            'roleLabels' => array_map(fn (string $r): string => $this->config->roleLabel($r), $user->roles),
            'groups' => $groups,
        ];
    }
}
