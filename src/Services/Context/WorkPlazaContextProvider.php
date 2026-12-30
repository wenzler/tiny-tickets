<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\TeamHierarchyService;
use TinyTickets\Support\ResourceOwnership;

/**
 * Work Plaza portal context provider: active catalogue/offering/workspace/
 * requester/approval-step attributes plus product ownership/team relations
 * used by portal-safe field/action projections and scoped product roles.
 */
final class WorkPlazaContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly ?TeamHierarchyService $teams = null)
    {
    }

    public function id(): string { return 'app:work_plaza:context.portal'; }
    public function appId(): string { return 'work_plaza'; }

    public function attributes(): array
    {
        return [
            'app:work_plaza:attr.actor.team_ids',
            'app:work_plaza:attr.actor.member_teams',
            'app:work_plaza:attr.actor.manager_teams',
            'app:work_plaza:attr.catalogue.category',
            'app:work_plaza:attr.catalogue.offering_id',
            'app:work_plaza:attr.workspace.type',
            'app:work_plaza:attr.workspace.id',
            'app:work_plaza:attr.requester.email',
            'app:work_plaza:attr.approval.step_status',
            'app:work_plaza:attr.approval.parent_status',
            'app:work_plaza:attr.product.owner_id',
            'app:work_plaza:attr.product.owner_team_id',
            'app:work_plaza:attr.product.shared_team_ids',
        ];
    }

    public function relations(): array
    {
        return [
            'app:work_plaza:rel.manager_teams',
            'app:work_plaza:rel.member_teams',
            'app:work_plaza:rel.owner_teams',
            'app:work_plaza:rel.shared_teams',
        ];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        $target = is_array($base['object'] ?? null) && $base['object'] !== []
            ? $base['object']
            : (is_array($request->object) ? $request->object : []);
        $raw = is_array($request->object) ? $request->object : $target;
        $tc = $this->teams?->contextFor($ctx, $request->activeTeamId);
        $teamIds = $tc?->teamIds ?? [];
        $memberTeams = $tc?->memberTeamIds ?? [];
        $managerTeams = $tc?->managedTeamIds ?? [];
        $attributes = [
            'app:work_plaza:attr.actor.team_ids' => array_values(array_map('strval', $teamIds)),
            'app:work_plaza:attr.actor.member_teams' => array_values(array_map('strval', $memberTeams)),
            'app:work_plaza:attr.actor.manager_teams' => array_values(array_map('strval', $managerTeams)),
        ];
        $category = $request->input['category'] ?? $request->query['category'] ?? $raw['category'] ?? null;
        if (is_scalar($category) && trim((string) $category) !== '') {
            $attributes['app:work_plaza:attr.catalogue.category'] = trim((string) $category);
        }
        $offeringId = $request->input['catalogueItemId'] ?? $request->query['catalogueItemId'] ?? $raw['offeringId'] ?? $raw['catalogueItemId'] ?? null;
        if (is_scalar($offeringId) && trim((string) $offeringId) !== '') {
            $attributes['app:work_plaza:attr.catalogue.offering_id'] = trim((string) $offeringId);
        }
        $workspaceType = $request->workspaceType ?? ($request->context['workspaceType'] ?? null);
        if (is_scalar($workspaceType) && trim((string) $workspaceType) !== '') {
            $attributes['app:work_plaza:attr.workspace.type'] = trim((string) $workspaceType);
        }
        if (is_scalar($request->workspaceId) && trim((string) $request->workspaceId) !== '') {
            $attributes['app:work_plaza:attr.workspace.id'] = trim((string) $request->workspaceId);
        }
        $email = strtolower(trim((string) ($ctx->user?->email ?? '')));
        if ($email !== '') {
            $attributes['app:work_plaza:attr.requester.email'] = $email;
        }
        $stepStatus = $base['object']['status'] ?? $raw['status'] ?? null;
        if (is_scalar($stepStatus) && trim((string) $stepStatus) !== '') {
            $attributes['app:work_plaza:attr.approval.step_status'] = trim((string) $stepStatus);
        }
        $parentStatus = $base['object']['parentStatus'] ?? $raw['parentStatus'] ?? null;
        if (is_scalar($parentStatus) && trim((string) $parentStatus) !== '') {
            $attributes['app:work_plaza:attr.approval.parent_status'] = trim((string) $parentStatus);
        }
        $ownerId = ResourceOwnership::ownerId($raw);
        if ($ownerId === null && isset($raw['userId']) && is_scalar($raw['userId']) && trim((string) $raw['userId']) !== '') {
            $ownerId = trim((string) $raw['userId']);
        }
        if ($ownerId === null && isset($base['object']['owner_id']) && is_scalar($base['object']['owner_id']) && trim((string) $base['object']['owner_id']) !== '') {
            $ownerId = trim((string) $base['object']['owner_id']);
        }
        $ownerTeamId = ResourceOwnership::ownerTeamId($raw);
        if ($ownerTeamId === null && isset($base['object']['owner_team_id']) && is_scalar($base['object']['owner_team_id']) && trim((string) $base['object']['owner_team_id']) !== '') {
            $ownerTeamId = trim((string) $base['object']['owner_team_id']);
        }
        $sharedTeams = ResourceOwnership::sharedTeams($raw);
        if ($sharedTeams === [] && is_array($base['object']['shared_team_ids'] ?? null)) {
            $sharedTeams = array_values(array_map('strval', $base['object']['shared_team_ids']));
        }
        if ($ownerId !== null) {
            $attributes['app:work_plaza:attr.product.owner_id'] = $ownerId;
        }
        if ($ownerTeamId !== null) {
            $attributes['app:work_plaza:attr.product.owner_team_id'] = $ownerTeamId;
        }
        $attributes['app:work_plaza:attr.product.shared_team_ids'] = $sharedTeams;
        $relations = [
            'app:work_plaza:rel.manager_teams' => array_values(array_map('strval', $managerTeams)),
            'app:work_plaza:rel.member_teams' => array_values(array_map('strval', $memberTeams)),
            'app:work_plaza:rel.owner_teams' => $ownerTeamId !== null ? [$ownerTeamId] : [],
            'app:work_plaza:rel.shared_teams' => $sharedTeams,
        ];
        return ['attributes' => $attributes, 'relations' => $relations];
    }
}
