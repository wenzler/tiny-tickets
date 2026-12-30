<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Services\TeamHierarchyService;
use TinyTickets\Support\ResourceOwnership;

/**
 * Skywriter platform/tenant/workspace and resource ownership context provider.
 * Supplies platform scope, actor team hierarchy, target site/host/resource and
 * canonical workload ownership/sharing attributes/relations.
 */
final class SkywriterContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly ?TeamHierarchyService $teams = null)
    {
    }

    public function id(): string { return 'app:skywriter:context.platform'; }
    public function appId(): string { return 'skywriter'; }

    public function attributes(): array
    {
        return [
            'app:skywriter:attr.actor.team_ids',
            'app:skywriter:attr.actor.member_teams',
            'app:skywriter:attr.actor.manager_teams',
            'app:skywriter:attr.actor.is_manager',
            'app:skywriter:attr.actor.platform_scope',
            'app:skywriter:attr.workspace.scope',
            'app:skywriter:attr.resource.site_id',
            'app:skywriter:attr.resource.host_id',
            'app:skywriter:attr.resource.type',
            'app:skywriter:attr.resource.owner_id',
            'app:skywriter:attr.resource.owner_team_id',
            'app:skywriter:attr.resource.shared_team_ids',
        ];
    }

    public function relations(): array
    {
        return [
            'app:skywriter:rel.manager_teams',
            'app:skywriter:rel.member_teams',
            'app:skywriter:rel.owner_teams',
            'app:skywriter:rel.shared_teams',
        ];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        $target = is_array($base['object'] ?? null) && $base['object'] !== []
            ? $base['object']
            : (is_array($request->object) ? $request->object : []);
        $raw = is_array($request->object) ? $request->object : $target;
        $tc = $this->teams?->contextFor($ctx, $request->activeTeamId);
        $managerTeams = $tc?->managedTeamIds ?? [];
        $memberTeams = $tc?->memberTeamIds ?? [];
        $teamIds = $tc?->teamIds ?? [];
        $platformScope = $ctx->isPlatformAdmin();
        if (!$platformScope) {
            foreach (($ctx->user?->assignments ?? []) as $assignment) {
                if ($assignment instanceof RoleAssignmentDTO && $assignment->scopeType === RoleAssignmentDTO::SCOPE_PLATFORM) {
                    $platformScope = true;
                    break;
                }
            }
        }
        $scope = $request->context['scopeType'] ?? $request->workspaceType ?? $raw['scope'] ?? null;
        if (!is_scalar($scope) || trim((string) $scope) === '') {
            $scope = $platformScope ? 'platform' : 'tenant';
        }
        $attributes = [
            'app:skywriter:attr.actor.team_ids' => array_values(array_map('strval', $teamIds)),
            'app:skywriter:attr.actor.member_teams' => array_values(array_map('strval', $memberTeams)),
            'app:skywriter:attr.actor.manager_teams' => array_values(array_map('strval', $managerTeams)),
            'app:skywriter:attr.actor.is_manager' => $managerTeams !== [],
            'app:skywriter:attr.actor.platform_scope' => $platformScope,
            'app:skywriter:attr.workspace.scope' => trim((string) $scope),
        ];
        foreach (['siteId' => 'site_id', 'hostId' => 'host_id', 'resourceType' => 'type'] as $field => $attr) {
            $value = $raw[$field] ?? $request->input[$field] ?? $request->query[$field] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $attributes['app:skywriter:attr.resource.' . $attr] = trim((string) $value);
            }
        }
        $ownerId = ResourceOwnership::ownerId($raw);
        if ($ownerId === null && isset($raw['owner_id']) && is_scalar($raw['owner_id']) && trim((string) $raw['owner_id']) !== '') {
            $ownerId = trim((string) $raw['owner_id']);
        }
        $ownerTeamId = ResourceOwnership::ownerTeamId($raw);
        if ($ownerTeamId === null && isset($raw['owner_team_id']) && is_scalar($raw['owner_team_id']) && trim((string) $raw['owner_team_id']) !== '') {
            $ownerTeamId = trim((string) $raw['owner_team_id']);
        }
        $sharedTeams = ResourceOwnership::sharedTeams($raw);
        if ($sharedTeams === [] && is_array($raw['shared_team_ids'] ?? null)) {
            $sharedTeams = array_values(array_map('strval', $raw['shared_team_ids']));
        }
        if ($ownerId !== null) {
            $attributes['app:skywriter:attr.resource.owner_id'] = $ownerId;
        }
        if ($ownerTeamId !== null) {
            $attributes['app:skywriter:attr.resource.owner_team_id'] = $ownerTeamId;
        }
        $attributes['app:skywriter:attr.resource.shared_team_ids'] = $sharedTeams;
        $relations = [
            'app:skywriter:rel.manager_teams' => array_values(array_map('strval', $managerTeams)),
            'app:skywriter:rel.member_teams' => array_values(array_map('strval', $memberTeams)),
            'app:skywriter:rel.owner_teams' => $ownerTeamId !== null ? [$ownerTeamId] : [],
            'app:skywriter:rel.shared_teams' => $sharedTeams,
        ];
        return ['attributes' => $attributes, 'relations' => $relations];
    }
}
