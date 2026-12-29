<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\TeamContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\ResourceOwnership;

/**
 * Shared team hierarchy and actor team-context resolution over canonical groups
 * and users. Child/sibling relationships never widen authority: direct managers
 * manage only their team (or declared subtree), members consume their team, and
 * tenant/platform scopes stay separate.
 */
final class TeamHierarchyService
{
    public function __construct(
        private readonly GroupRepositoryInterface $groups,
        private readonly UserRepositoryInterface $users,
    ) {
    }

    /** @return array<string,GroupDTO> */
    public function groupsById(string $tenantId): array
    {
        $out = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $out[$group->id] = $group;
        }
        return $out;
    }

    public function findTeam(string $tenantId, string $teamId): ?GroupDTO
    {
        if (trim($teamId) === '') {
            return null;
        }
        return $this->groupsById($tenantId)[$teamId] ?? null;
    }

    /** @return GroupDTO[] */
    public function activeTeams(string $tenantId): array
    {
        return array_values(array_filter($this->groups->forTenant($tenantId), static fn (GroupDTO $g): bool => $g->active));
    }

    /** @return string[] */
    public function childrenIds(string $tenantId, string $parentId): array
    {
        if ($parentId === '') {
            return [];
        }
        $out = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            if ($group->parentId === $parentId) {
                $out[] = $group->id;
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /** @return string[] descendant team ids excluding the root, bounded and cycle-safe */
    public function descendantIds(string $tenantId, string $teamId, int $maxDepth = 10, bool $activeOnly = false): array
    {
        $teamId = trim($teamId);
        if ($teamId === '') {
            return [];
        }
        $maxDepth = max(1, min(10, $maxDepth));
        $groups = $this->groupsById($tenantId);
        if (!isset($groups[$teamId])) {
            return [];
        }
        $children = [];
        foreach ($groups as $group) {
            if ($group->parentId === null || $group->parentId === '') {
                continue;
            }
            if ($activeOnly && !$group->active) {
                continue;
            }
            $children[$group->parentId][] = $group->id;
        }
        foreach ($children as &$ids) {
            sort($ids, SORT_STRING);
        }
        unset($ids);
        $out = [];
        $visited = [$teamId => true];
        $queue = [[$teamId, 0]];
        while ($queue !== []) {
            [$current, $depth] = array_shift($queue);
            if ($depth >= $maxDepth) {
                continue;
            }
            foreach ($children[$current] ?? [] as $childId) {
                if (isset($visited[$childId])) {
                    continue;
                }
                $visited[$childId] = true;
                $out[] = $childId;
                $queue[] = [$childId, $depth + 1];
            }
        }
        sort($out, SORT_STRING);
        return array_values(array_unique($out));
    }

    /** @return string[] ancestor team ids excluding the team itself, cycle-safe */
    public function ancestorIds(string $tenantId, string $teamId, int $maxDepth = 10): array
    {
        $teamId = trim($teamId);
        if ($teamId === '') {
            return [];
        }
        $maxDepth = max(1, min(10, $maxDepth));
        $groups = $this->groupsById($tenantId);
        $out = [];
        $visited = [$teamId => true];
        $current = $groups[$teamId] ?? null;
        $depth = 0;
        while ($current !== null && $current->parentId !== null && $depth < $maxDepth) {
            $parentId = $current->parentId;
            if (isset($visited[$parentId])) {
                break;
            }
            $visited[$parentId] = true;
            $out[] = $parentId;
            $current = $groups[$parentId] ?? null;
            $depth++;
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /** Validate parent existence, tenant scope, active state and cycles. */
    public function parentError(string $tenantId, ?string $teamId, ?string $parentId, ?array $groupsById = null): ?string
    {
        $parentId = $parentId !== null ? trim($parentId) : '';
        if ($parentId === '') {
            return null;
        }
        $groups = $groupsById ?? $this->groupsById($tenantId);
        if ($teamId !== null && $teamId !== '' && $parentId === $teamId) {
            return 'A team cannot be its own parent.';
        }
        $parent = $groups[$parentId] ?? null;
        if ($parent === null || $parent->tenantId !== $tenantId) {
            return 'Select an existing parent team from this tenant.';
        }
        if (!$parent->active) {
            return 'Select an active parent team.';
        }
        if ($teamId !== null && $teamId !== '') {
            $visited = [$teamId => true];
            $cursor = $parent;
            $guard = 0;
            while ($cursor !== null && $guard <= count($groups) + 1) {
                if (isset($visited[$cursor->id])) {
                    return 'Team hierarchy cannot contain a cycle.';
                }
                $visited[$cursor->id] = true;
                if ($cursor->parentId === null || $cursor->parentId === '') {
                    break;
                }
                $cursor = $groups[$cursor->parentId] ?? null;
                $guard++;
            }
        }
        return null;
    }

    public function contextFor(AuthContextDTO $ctx, ?string $activeTeamId = null): TeamContextDTO
    {
        if ($ctx->user === null) {
            return new TeamContextDTO($ctx->tenant->id, null, null);
        }
        return $this->contextForUser($ctx->user, $ctx->tenant->id, $activeTeamId);
    }

    public function contextForUser(UserDTO $user, ?string $tenantId = null, ?string $activeTeamId = null): TeamContextDTO
    {
        $tenantId = $tenantId ?? (string) $user->tenantId;
        $groups = $this->groupsById($tenantId);
        $memberTeams = [];
        foreach ($groups as $group) {
            if ($group->active && $user->isMemberOf($group->id)) {
                $memberTeams[] = $group->id;
            }
        }
        $managerTeams = [];
        $deputyTeams = [];
        foreach ($groups as $group) {
            if (!$group->active) {
                continue;
            }
            if (in_array($user->id, $group->managerIds, true)) {
                $managerTeams[] = $group->id;
            }
            if (in_array($user->id, $group->deputyIds, true)) {
                $deputyTeams[] = $group->id;
            }
        }
        sort($memberTeams, SORT_STRING);
        sort($managerTeams, SORT_STRING);
        sort($deputyTeams, SORT_STRING);
        $managedTeams = array_values(array_unique(array_merge($managerTeams, $deputyTeams)));
        sort($managedTeams, SORT_STRING);
        $managedSubtree = [];
        foreach ($managedTeams as $teamId) {
            $managedSubtree[] = $teamId;
            foreach ($this->descendantIds($tenantId, $teamId, 10, true) as $childId) {
                $managedSubtree[] = $childId;
            }
        }
        $managedSubtree = array_values(array_unique($managedSubtree));
        sort($managedSubtree, SORT_STRING);
        $teamSubtree = [];
        $roots = array_values(array_unique(array_merge($memberTeams, $managedTeams)));
        foreach ($roots as $teamId) {
            $teamSubtree[] = $teamId;
            foreach ($this->descendantIds($tenantId, $teamId, 10, true) as $childId) {
                $teamSubtree[] = $childId;
            }
        }
        $teamSubtree = array_values(array_unique($teamSubtree));
        sort($teamSubtree, SORT_STRING);
        $teamIds = array_values(array_unique(array_merge($memberTeams, $managedTeams)));
        sort($teamIds, SORT_STRING);
        $active = null;
        if ($activeTeamId !== null && trim($activeTeamId) !== '') {
            $candidate = trim($activeTeamId);
            if (isset($groups[$candidate]) && $groups[$candidate]->active) {
                $active = $candidate;
            }
        }
        return new TeamContextDTO(
            tenantId: $tenantId,
            userId: $user->id,
            activeTeamId: $active,
            memberTeamIds: $memberTeams,
            managerTeamIds: $managerTeams,
            deputyTeamIds: $deputyTeams,
            managedTeamIds: $managedTeams,
            managedSubtreeIds: $managedSubtree,
            teamSubtreeIds: $teamSubtree,
            teamIds: $teamIds,
        );
    }

    public function isMemberOf(string $tenantId, string $userId, string $teamId): bool
    {
        $user = $this->users->findById($userId);
        if ($user === null || ($user->tenantId !== null && $user->tenantId !== $tenantId)) {
            return false;
        }
        $group = $this->findTeam($tenantId, $teamId);
        return $group !== null && $group->active && $user->isMemberOf($teamId);
    }

    public function isManagerOf(string $tenantId, string $userId, string $teamId, bool $includeSubtree = false): bool
    {
        $user = $this->users->findById($userId);
        if ($user === null || ($user->tenantId !== null && $user->tenantId !== $tenantId)) {
            return false;
        }
        $tc = $this->contextForUser($user, $tenantId);
        return $tc->canManage($teamId) || ($includeSubtree && $tc->managesSubtree($teamId));
    }

    /**
     * Build capability-evaluation context from actor team relations and target
     * ownership/sharing metadata. Computed scope sets replace caller values so
     * base context cannot widen team/owner/consuming scopes.
     *
     * @param array<string,mixed> $target
     * @param array<string,mixed> $base
     * @return array<string,mixed>
     */
    public function evaluationContext(AuthContextDTO $ctx, array $target = [], ?string $activeTeamId = null, array $base = []): array
    {
        $tc = $this->contextFor($ctx, $activeTeamId);
        $out = $base;
        $targetTeamId = ResourceOwnership::ownerTeamId($target);
        if ($targetTeamId === null && isset($target['teamId']) && is_scalar($target['teamId']) && trim((string) $target['teamId']) !== '') {
            $targetTeamId = trim((string) $target['teamId']);
        }
        if ($targetTeamId !== null && $targetTeamId !== '') {
            // Target-aware scope sets: team assignment matches only the target
            // team the actor is related to; team_subtree matches only actor
            // roots whose bounded subtree contains the target team.
            $out['teamIds'] = in_array($targetTeamId, $tc->teamIds, true) ? [$targetTeamId] : [];
            $roots = [];
            foreach (array_values(array_unique(array_merge($tc->memberTeamIds, $tc->managedTeamIds))) as $root) {
                if ($root === $targetTeamId || in_array($targetTeamId, $this->descendantIds($tc->tenantId, $root, 10, true), true)) {
                    $roots[] = $root;
                }
            }
            sort($roots, SORT_STRING);
            $out['teamSubtreeIds'] = array_values(array_unique($roots));
            $out['team_subtreeIds'] = $out['teamSubtreeIds'];
        } else {
            $out['teamIds'] = $tc->teamIds;
            $out['teamSubtreeIds'] = $tc->teamSubtreeIds;
            $out['team_subtreeIds'] = $tc->teamSubtreeIds;
        }
        $out['managerTeamIds'] = $tc->managedTeamIds;
        $out['memberTeamIds'] = $tc->memberTeamIds;
        unset(
            $out['ownerId'],
            $out['ownerIds'],
            $out['consumingTeamId'],
            $out['consumingTeamIds'],
            $out['consuming_teamId'],
            $out['consuming_teamIds']
        );
        $ownerId = ResourceOwnership::ownerId($target);
        if ($ownerId !== null) {
            $out['ownerId'] = $ownerId;
            $out['ownerIds'] = [$ownerId];
        }
        $shared = ResourceOwnership::sharedTeams($target);
        $consuming = array_values(array_intersect($shared, $tc->teamIds));
        if ($consuming !== []) {
            $out['consumingTeamIds'] = $consuming;
            $out['consuming_teamIds'] = $consuming;
        }
        if ($tc->activeTeamId !== null) {
            $out['teamId'] = $tc->activeTeamId;
        }
        return $out;
    }
}
