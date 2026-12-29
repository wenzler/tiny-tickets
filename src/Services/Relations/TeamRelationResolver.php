<?php

declare(strict_types=1);

namespace TinyTickets\Services\Relations;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\RelationResolverInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Model\RelationDefinition;
use TinyTickets\Services\TeamHierarchyService;

/** Canonical team hierarchy/membership resolver projected from groups and users. */
final class TeamRelationResolver implements RelationResolverInterface
{
    public function __construct(
        private readonly GroupRepositoryInterface $groups,
        private readonly UserRepositoryInterface $users,
        private readonly TeamHierarchyService $teams,
        private readonly string $resolverId = 'membership',
    ) {
    }

    public function id(): string
    {
        return $this->resolverId;
    }

    public function resolve(string $tenantId, RelationDefinition $relation, array $source, int $maxDepth): array
    {
        $kind = $this->kind($relation);
        $teamId = $this->teamIdForSource($relation, $source);
        $userId = $this->userIdForSource($relation, $source);
        return match ($kind) {
            'subtree' => $teamId !== '' ? $this->teams->descendantIds($tenantId, $teamId, $maxDepth, false) : [],
            'children' => $teamId !== '' ? $this->teams->childrenIds($tenantId, $teamId) : [],
            'parent' => $this->parentIds($tenantId, $teamId),
            'ancestors' => $teamId !== '' ? $this->teams->ancestorIds($tenantId, $teamId, $maxDepth) : [],
            'members' => $teamId !== '' ? $this->memberIds($tenantId, $teamId) : [],
            'managers' => $teamId !== '' ? $this->teamRoleIds($tenantId, $teamId, 'managerIds') : [],
            'deputies' => $teamId !== '' ? $this->teamRoleIds($tenantId, $teamId, 'deputyIds') : [],
            'memberships' => $userId !== '' ? $this->teamIdsForUser($tenantId, $userId, 'member') : [],
            'managed_teams' => $userId !== '' ? $this->teamIdsForUser($tenantId, $userId, 'manager') : [],
            default => [],
        };
    }

    public function reverse(string $tenantId, RelationDefinition $relation, array $target, int $maxDepth): array
    {
        $kind = $this->kind($relation);
        $teamId = $this->teamIdForSource($relation, $target);
        $userId = $this->userIdForSource($relation, $target);
        $targetType = strtolower(trim((string) ($target['type'] ?? '')));
        if ($teamId === '' && $userId === '' && is_scalar($target['id'] ?? null)) {
            if (in_array($targetType, ['team', 'group'], true) || in_array(strtolower($relation->toType), ['team', 'group'], true)) {
                $teamId = trim((string) $target['id']);
            } else {
                $userId = trim((string) $target['id']);
            }
        }
        return match ($kind) {
            'subtree' => $teamId !== '' ? $this->teams->ancestorIds($tenantId, $teamId, $maxDepth) : [],
            'children' => $teamId !== '' ? $this->parentIds($tenantId, $teamId) : [],
            'parent' => $teamId !== '' ? $this->teams->childrenIds($tenantId, $teamId) : [],
            'ancestors' => $teamId !== '' ? $this->teams->descendantIds($tenantId, $teamId, $maxDepth, false) : [],
            'members' => $teamId !== '' ? $this->memberIds($tenantId, $teamId) : [],
            'managers' => $userId !== '' ? $this->teamIdsForUser($tenantId, $userId, 'manager') : [],
            'deputies' => $userId !== '' ? $this->teamIdsForUser($tenantId, $userId, 'deputy') : [],
            'memberships' => $teamId !== '' ? $this->memberIds($tenantId, $teamId) : [],
            'managed_teams' => $teamId !== '' ? array_values(array_unique(array_merge(
                $this->teamRoleIds($tenantId, $teamId, 'managerIds'),
                $this->teamRoleIds($tenantId, $teamId, 'deputyIds')
            ))) : [],
            default => [],
        };
    }

    private function kind(RelationDefinition $relation): string
    {
        $meta = $relation->metadata;
        $raw = strtolower(trim((string) ($meta['kind'] ?? $meta['relationKind'] ?? $meta['relation'] ?? '')));
        if ($raw !== '') {
            return match ($raw) {
                'team_subtree', 'descendants' => 'subtree',
                'child' => 'children',
                'ancestor' => 'ancestors',
                'member', 'team_members' => 'members',
                'manager', 'team_managers' => 'managers',
                'deputy', 'deputies', 'team_deputies' => 'deputies',
                'teams', 'user_teams', 'member_teams' => 'memberships',
                'managed', 'managed_team_ids' => 'managed_teams',
                default => $raw,
            };
        }
        if ($relation->traversal === 'subtree' || $relation->scopeKind === 'team_subtree') {
            return 'subtree';
        }
        $from = strtolower($relation->fromType);
        $to = strtolower($relation->toType);
        if (in_array($to, ['user', 'principal'], true)) {
            return 'members';
        }
        if (in_array($from, ['user', 'principal'], true)) {
            return 'memberships';
        }
        if (in_array($from, ['team', 'group'], true) && in_array($to, ['team', 'group'], true)) {
            return 'children';
        }
        return 'members';
    }

    private function teamIdForSource(RelationDefinition $relation, array $source): string
    {
        foreach (['teamId', 'groupId'] as $key) {
            if (isset($source[$key]) && is_scalar($source[$key]) && trim((string) $source[$key]) !== '') {
                return trim((string) $source[$key]);
            }
        }
        $type = strtolower(trim((string) ($source['type'] ?? '')));
        if (in_array($type, ['team', 'group'], true)) {
            return is_scalar($source['id'] ?? null) ? trim((string) $source['id']) : '';
        }
        if (array_key_exists('parentId', $source) || array_key_exists('managerIds', $source)) {
            return is_scalar($source['id'] ?? null) ? trim((string) $source['id']) : '';
        }
        if (in_array(strtolower($relation->fromType), ['team', 'group'], true) && is_scalar($source['id'] ?? null)) {
            return trim((string) $source['id']);
        }
        return '';
    }

    private function userIdForSource(RelationDefinition $relation, array $source): string
    {
        foreach (['userId', 'principalId'] as $key) {
            if (isset($source[$key]) && is_scalar($source[$key]) && trim((string) $source[$key]) !== '') {
                return trim((string) $source[$key]);
            }
        }
        $type = strtolower(trim((string) ($source['type'] ?? '')));
        if (in_array($type, ['user', 'principal'], true)) {
            return is_scalar($source['id'] ?? null) ? trim((string) $source['id']) : '';
        }
        if (in_array(strtolower($relation->fromType), ['user', 'principal'], true) && is_scalar($source['id'] ?? null)) {
            return trim((string) $source['id']);
        }
        return '';
    }

    /** @return string[] */
    private function parentIds(string $tenantId, string $teamId): array
    {
        if ($teamId === '') {
            return [];
        }
        $group = $this->teams->findTeam($tenantId, $teamId);
        return $group !== null && $group->parentId !== null ? [$group->parentId] : [];
    }

    /** @return string[] */
    private function memberIds(string $tenantId, string $teamId): array
    {
        $out = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if ($user->active && $user->isMemberOf($teamId)) {
                $out[] = $user->id;
            }
        }
        sort($out, SORT_STRING);
        return array_values(array_unique($out));
    }

    /** @return string[] */
    private function teamRoleIds(string $tenantId, string $teamId, string $field): array
    {
        $group = $this->teams->findTeam($tenantId, $teamId);
        if ($group === null) {
            return [];
        }
        $ids = $field === 'managerIds' ? $group->managerIds : $group->deputyIds;
        $active = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if ($user->active) {
                $active[$user->id] = true;
            }
        }
        $out = [];
        foreach ($ids as $id) {
            if (isset($active[$id])) {
                $out[] = $id;
            }
        }
        sort($out, SORT_STRING);
        return array_values(array_unique($out));
    }

    /** @return string[] */
    private function teamIdsForUser(string $tenantId, string $userId, string $mode): array
    {
        $user = $this->users->findById($userId);
        if ($user === null || ($user->tenantId !== null && $user->tenantId !== $tenantId)) {
            return [];
        }
        $out = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            if (!$group->active) {
                continue;
            }
            $matched = match ($mode) {
                'manager' => in_array($userId, $group->managerIds, true),
                'deputy' => in_array($userId, $group->deputyIds, true),
                default => $user->isMemberOf($group->id),
            };
            if ($matched) {
                $out[] = $group->id;
            }
        }
        sort($out, SORT_STRING);
        return array_values(array_unique($out));
    }
}
