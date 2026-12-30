<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\CeremonySessionRepositoryInterface;
use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\Prince2Service;
use TinyTickets\Services\ProjectAccessService;
use TinyTickets\Services\TeamHierarchyService;

/**
 * Scope Crepe context provider: actor accessible projects/team hierarchy,
 * target project methodology/state/ownership membership, PRINCE2 role slots,
 * tailoring/tolerance and workspace context.
 */
final class ScopeCrepeContextProvider implements ContextProviderInterface
{
    public function __construct(
        private readonly ?ProjectAccessService $access = null,
        private readonly ?ProjectRepositoryInterface $projects = null,
        private readonly ?WorkItemRepositoryInterface $workItems = null,
        private readonly ?SprintRepositoryInterface $sprints = null,
        private readonly ?CeremonySessionRepositoryInterface $ceremonies = null,
        private readonly ?Prince2Service $prince2 = null,
        private readonly ?TeamHierarchyService $teams = null,
    ) {
    }

    public function id(): string { return 'app:scope_crepe:context.project'; }
    public function appId(): string { return 'scope_crepe'; }

    public function attributes(): array
    {
        return [
            'app:scope_crepe:attr.actor.team_ids',
            'app:scope_crepe:attr.actor.member_teams',
            'app:scope_crepe:attr.actor.manager_teams',
            'app:scope_crepe:attr.actor.is_manager',
            'app:scope_crepe:attr.actor.project_ids',
            'app:scope_crepe:attr.actor.project_roles',
            'app:scope_crepe:attr.project.id',
            'app:scope_crepe:attr.project.type',
            'app:scope_crepe:attr.project.status',
            'app:scope_crepe:attr.project.archived',
            'app:scope_crepe:attr.project.governance_framework',
            'app:scope_crepe:attr.project.lead_id',
            'app:scope_crepe:attr.project.member_ids',
            'app:scope_crepe:attr.prince2.board_roles',
            'app:scope_crepe:attr.prince2.roles',
            'app:scope_crepe:attr.prince2.stage',
            'app:scope_crepe:attr.prince2.tailoring_size',
            'app:scope_crepe:attr.prince2.tolerance_status',
            'app:scope_crepe:attr.prince2.tolerance_exceeded',
            'app:scope_crepe:attr.workspace.type',
            'app:scope_crepe:attr.workspace.id',
        ];
    }

    public function relations(): array
    {
        return [
            'app:scope_crepe:rel.manager_teams',
            'app:scope_crepe:rel.member_teams',
            'app:scope_crepe:rel.project_owner_teams',
            'app:scope_crepe:rel.project_shared_teams',
        ];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        $raw = is_array($request->object) ? $request->object : [];
        $projectId = $this->projectIdFor($ctx, $request, $raw);
        $project = $projectId !== null ? $this->projects?->find($ctx->tenant->id, $projectId) : null;
        $tc = $this->teams?->contextFor($ctx, $request->activeTeamId);
        $teamIds = array_values(array_map('strval', $tc?->teamIds ?? []));
        $memberTeams = array_values(array_map('strval', $tc?->memberTeamIds ?? []));
        $managerTeams = array_values(array_map('strval', $tc?->managedTeamIds ?? []));

        $accessible = $this->access?->accessibleProjectIds($ctx, 'app:scope_crepe:projects.view');
        if ($accessible === null && $this->projects !== null) {
            $accessible = array_map(static fn ($p): string => $p->id, $this->projects->forTenant($ctx->tenant->id));
        }
        $accessible = array_values(array_map('strval', $accessible ?? []));
        $projectRoles = $project !== null ? ($this->access?->projectRolesForContext($ctx, $project->id) ?? []) : [];

        $attributes = [
            'app:scope_crepe:attr.actor.team_ids' => $teamIds,
            'app:scope_crepe:attr.actor.member_teams' => $memberTeams,
            'app:scope_crepe:attr.actor.manager_teams' => $managerTeams,
            'app:scope_crepe:attr.actor.is_manager' => $managerTeams !== [],
            'app:scope_crepe:attr.actor.project_ids' => $accessible,
            'app:scope_crepe:attr.actor.project_roles' => $projectRoles,
        ];
        $workspaceType = $request->workspaceType ?? ($request->context['workspaceType'] ?? null);
        $workspaceId = $request->workspaceId ?? ($request->context['workspaceId'] ?? null);
        if (is_string($workspaceType) && trim($workspaceType) !== '') {
            $attributes['app:scope_crepe:attr.workspace.type'] = trim($workspaceType);
        }
        if (is_string($workspaceId) && trim($workspaceId) !== '') {
            $attributes['app:scope_crepe:attr.workspace.id'] = trim($workspaceId);
        }
        if ($project !== null) {
            $attributes['app:scope_crepe:attr.project.id'] = $project->id;
            $attributes['app:scope_crepe:attr.project.type'] = $project->type;
            $attributes['app:scope_crepe:attr.project.status'] = $project->status;
            $attributes['app:scope_crepe:attr.project.archived'] = $project->archived;
            $attributes['app:scope_crepe:attr.project.governance_framework'] = $project->governanceFramework;
            if ($project->leadId !== null && $project->leadId !== '') {
                $attributes['app:scope_crepe:attr.project.lead_id'] = $project->leadId;
            }
            $attributes['app:scope_crepe:attr.project.member_ids'] = array_values($project->memberIds);
            if (!isset($attributes['app:scope_crepe:attr.workspace.type'])) {
                $attributes['app:scope_crepe:attr.workspace.type'] = 'project';
            }
            if (!isset($attributes['app:scope_crepe:attr.workspace.id'])) {
                $attributes['app:scope_crepe:attr.workspace.id'] = $project->id;
            }
            if ($project->governanceFramework === 'prince2' && $this->prince2 !== null) {
                $governance = $this->prince2->contextView($ctx, $project);
                $attributes['app:scope_crepe:attr.prince2.roles'] = array_values(array_map('strval', $governance['assignedRoles'] ?? []));
                $attributes['app:scope_crepe:attr.prince2.board_roles'] = array_values(array_map('strval', $governance['assignedBoardRoles'] ?? []));
                $attributes['app:scope_crepe:attr.prince2.stage'] = (string) ($governance['stage'] ?? 'delivery');
                $attributes['app:scope_crepe:attr.prince2.tailoring_size'] = (string) ($governance['tailoringSize'] ?? 'medium');
                $attributes['app:scope_crepe:attr.prince2.tolerance_status'] = (string) ($governance['toleranceStatus'] ?? 'within');
                $attributes['app:scope_crepe:attr.prince2.tolerance_exceeded'] = (bool) ($governance['toleranceExceeded'] ?? false);
            }
        }
        $relations = [
            'app:scope_crepe:rel.manager_teams' => $managerTeams,
            'app:scope_crepe:rel.member_teams' => $memberTeams,
            'app:scope_crepe:rel.project_owner_teams' => [],
            'app:scope_crepe:rel.project_shared_teams' => [],
        ];
        return ['attributes' => $attributes, 'relations' => $relations];
    }

    /** @param array<string,mixed> $raw */
    private function projectIdFor(AuthContextDTO $ctx, EvaluationContextRequestDTO $request, array $raw): ?string
    {
        foreach ([
            $raw['projectId'] ?? null,
            $request->objectId !== null && $this->isProjectType($request->objectType) ? $request->objectId : null,
            $request->input['projectId'] ?? null,
            $request->query['projectId'] ?? null,
            $request->context['projectId'] ?? null,
            ($request->workspaceType ?? null) === 'project' ? ($request->workspaceId ?? null) : null,
        ] as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }
        if ($request->objectType === 'app:scope_crepe:work_item' && $request->objectId !== null && $this->workItems !== null) {
            $item = $this->workItems->find($ctx->tenant->id, $request->objectId);
            if ($item !== null && $item->projectId !== '') return $item->projectId;
        }
        if ($request->objectType === 'app:scope_crepe:sprint' && $request->objectId !== null && $this->sprints !== null) {
            $sprint = $this->sprints->find($ctx->tenant->id, $request->objectId);
            if ($sprint !== null && $sprint->projectId !== '') return $sprint->projectId;
        }
        if ($request->objectType === 'app:scope_crepe:ceremony_record' && $request->objectId !== null && $this->ceremonies !== null) {
            $session = $this->ceremonies->find($ctx->tenant->id, $request->objectId);
            if ($session !== null && $session->projectId !== '') return $session->projectId;
        }
        return null;
    }

    private function isProjectType(?string $type): bool
    {
        return $type === 'app:scope_crepe:project' || $type === 'project';
    }
}
