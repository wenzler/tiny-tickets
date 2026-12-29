<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\TeamHierarchyService;
use TinyTickets\Support\ResourceOwnership;

/** Sale Sail manager/owner/team context provider over shared team hierarchy and ownership fields. */
final class SaleSailContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly ?TeamHierarchyService $teams = null)
    {
    }

    public function id(): string { return 'app:sale_sail:context.ownership'; }
    public function appId(): string { return 'sale_sail'; }

    public function attributes(): array
    {
        return [
            'app:sale_sail:attr.actor.manager_teams',
            'app:sale_sail:attr.actor.member_teams',
            'app:sale_sail:attr.actor.team_ids',
            'app:sale_sail:attr.actor.is_manager',
            'app:sale_sail:attr.record.owner_id',
            'app:sale_sail:attr.record.owner_team_id',
            'app:sale_sail:attr.record.shared_team_ids',
        ];
    }

    public function relations(): array
    {
        return [
            'app:sale_sail:rel.manager_teams',
            'app:sale_sail:rel.member_teams',
            'app:sale_sail:rel.owner_teams',
            'app:sale_sail:rel.shared_teams',
        ];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        $target = is_array($base['object'] ?? null) && $base['object'] !== [] ? $base['object'] : ($request->object ?? []);
        if (!is_array($target)) {
            $target = [];
        }
        $ownerTeamId = ResourceOwnership::ownerTeamId($target);
        if ($ownerTeamId === null && isset($target['ownerTeamId']) && is_scalar($target['ownerTeamId'])) {
            $ownerTeamId = trim((string) $target['ownerTeamId']) ?: null;
        }
        $ownerId = ResourceOwnership::ownerId($target);
        $sharedTeams = ResourceOwnership::sharedTeams($target);
        $tc = $this->teams?->contextFor($ctx, $request->activeTeamId);
        $managerTeams = $tc?->managedTeamIds ?? [];
        $memberTeams = $tc?->memberTeamIds ?? [];
        $teamIds = $tc?->teamIds ?? [];
        $attributes = [
            'app:sale_sail:attr.actor.manager_teams' => $managerTeams,
            'app:sale_sail:attr.actor.member_teams' => $memberTeams,
            'app:sale_sail:attr.actor.team_ids' => $teamIds,
            'app:sale_sail:attr.actor.is_manager' => $managerTeams !== [],
            'app:sale_sail:attr.record.shared_team_ids' => $sharedTeams,
        ];
        if ($ownerId !== null) {
            $attributes['app:sale_sail:attr.record.owner_id'] = $ownerId;
        }
        if ($ownerTeamId !== null) {
            $attributes['app:sale_sail:attr.record.owner_team_id'] = $ownerTeamId;
        }
        $relations = [
            'app:sale_sail:rel.manager_teams' => $managerTeams,
            'app:sale_sail:rel.member_teams' => $memberTeams,
            'app:sale_sail:rel.owner_teams' => $ownerTeamId !== null ? [$ownerTeamId] : [],
            'app:sale_sail:rel.shared_teams' => $sharedTeams,
        ];
        return ['attributes' => $attributes, 'relations' => $relations];
    }
}
