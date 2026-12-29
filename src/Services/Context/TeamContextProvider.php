<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\TeamHierarchyService;

/** Standard team hierarchy, active team and target-aware ownership/consuming scope provider. */
final class TeamContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly TeamHierarchyService $teams)
    {
    }

    public function id(): string { return 'core:context.teams'; }
    public function appId(): string { return 'core'; }

    public function attributes(): array
    {
        return [
            'core.attr.team.ids',
            'core.attr.team.member_ids',
            'core.attr.team.manager_ids',
            'core.attr.team.deputy_ids',
            'core.attr.team.managed_ids',
            'core.attr.team.managed_subtree_ids',
            'core.attr.team.subtree_ids',
            'core.attr.team.active_id',
            'core.attr.team.consuming_ids',
        ];
    }

    public function relations(): array
    {
        return ['core.rel.actor_teams', 'core.rel.managed_teams', 'core.rel.team_subtree'];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        $target = is_array($base['object'] ?? null) ? $base['object'] : ($request->object ?? []);
        if (!isset($target['ownerId']) && isset($target['owner_id'])) {
            $target['ownerId'] = $target['owner_id'];
        }
        if (!isset($target['ownerTeamId']) && isset($target['owner_team_id'])) {
            $target['ownerTeamId'] = $target['owner_team_id'];
        }
        if (!array_key_exists('sharedWith', $target) && is_array($target['shared_team_ids'] ?? null)) {
            $target['sharedWith'] = $target['shared_team_ids'];
        }
        $tc = $this->teams->contextFor($ctx, $request->activeTeamId);
        $eval = $this->teams->evaluationContext($ctx, $target, $request->activeTeamId);
        $scope = [
            'team_ids' => array_values(array_map('strval', $eval['teamIds'] ?? [])),
            'team_subtree_ids' => array_values(array_map('strval', $eval['teamSubtreeIds'] ?? $eval['team_subtreeIds'] ?? [])),
            'owner_ids' => array_values(array_map('strval', $eval['ownerIds'] ?? [])),
            'consuming_team_ids' => array_values(array_map('strval', $eval['consumingTeamIds'] ?? $eval['consuming_teamIds'] ?? [])),
        ];
        $teams = [
            'active_team_id' => $tc->activeTeamId,
            'member_team_ids' => $tc->memberTeamIds,
            'manager_team_ids' => $tc->managerTeamIds,
            'deputy_team_ids' => $tc->deputyTeamIds,
            'managed_team_ids' => $tc->managedTeamIds,
            'managed_subtree_ids' => $tc->managedSubtreeIds,
            'team_subtree_ids' => $tc->teamSubtreeIds,
            'team_ids' => $tc->teamIds,
            'consuming_team_ids' => $scope['consuming_team_ids'],
        ];
        $attributes = [
            'core.attr.team.ids' => $tc->teamIds,
            'core.attr.team.member_ids' => $tc->memberTeamIds,
            'core.attr.team.manager_ids' => $tc->managerTeamIds,
            'core.attr.team.deputy_ids' => $tc->deputyTeamIds,
            'core.attr.team.managed_ids' => $tc->managedTeamIds,
            'core.attr.team.managed_subtree_ids' => $tc->managedSubtreeIds,
            'core.attr.team.subtree_ids' => $tc->teamSubtreeIds,
            'core.attr.team.consuming_ids' => $scope['consuming_team_ids'],
        ];
        if ($tc->activeTeamId !== null) {
            $attributes['core.attr.team.active_id'] = $tc->activeTeamId;
        }
        return [
            'teams' => $teams,
            'scope' => $scope,
            'attributes' => $attributes,
            'relations' => [
                'core.rel.actor_teams' => $tc->teamIds,
                'core.rel.managed_teams' => $tc->managedTeamIds,
                'core.rel.team_subtree' => $tc->teamSubtreeIds,
            ],
        ];
    }
}
