<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\DrawerAccessService;
use TinyTickets\Services\TeamHierarchyService;

/**
 * Doc Drawer context provider: active drawer/workspace/node/editor context,
 * accessible drawer ids, drawer roles and team ownership relations.
 */
final class DrawerContextProvider implements ContextProviderInterface
{
    public function __construct(
        private readonly ?DrawerAccessService $access = null,
        private readonly ?DrawerRepositoryInterface $drawers = null,
        private readonly ?TeamHierarchyService $teams = null,
    ) {
    }

    public function id(): string { return 'app:doc_drawer:context.drawer'; }
    public function appId(): string { return 'doc_drawer'; }

    public function attributes(): array
    {
        return [
            'app:doc_drawer:attr.actor.team_ids',
            'app:doc_drawer:attr.actor.member_teams',
            'app:doc_drawer:attr.actor.manager_teams',
            'app:doc_drawer:attr.actor.drawer_ids',
            'app:doc_drawer:attr.actor.drawer_roles',
            'app:doc_drawer:attr.drawer.id',
            'app:doc_drawer:attr.drawer.key',
            'app:doc_drawer:attr.drawer.visibility',
            'app:doc_drawer:attr.drawer.team_id',
            'app:doc_drawer:attr.drawer.archived',
            'app:doc_drawer:attr.node.id',
            'app:doc_drawer:attr.node.type',
            'app:doc_drawer:attr.node.title',
            'app:doc_drawer:attr.node.restricted',
            'app:doc_drawer:attr.node.archived',
            'app:doc_drawer:attr.node.inherit_access',
            'app:doc_drawer:attr.node.access_count',
            'app:doc_drawer:attr.workspace.type',
            'app:doc_drawer:attr.workspace.id',
            'app:doc_drawer:attr.editor.mode',
        ];
    }

    public function relations(): array
    {
        return [
            'app:doc_drawer:rel.manager_teams',
            'app:doc_drawer:rel.member_teams',
            'app:doc_drawer:rel.drawer_owner_teams',
            'app:doc_drawer:rel.drawer_shared_teams',
        ];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        $raw = is_array($request->object) ? $request->object : [];
        $tc = $this->teams?->contextFor($ctx, $request->activeTeamId);
        $teamIds = array_values(array_map('strval', $tc?->teamIds ?? []));
        $memberTeams = array_values(array_map('strval', $tc?->memberTeamIds ?? []));
        $managerTeams = array_values(array_map('strval', $tc?->managedTeamIds ?? []));

        $accessibleDrawers = [];
        if ($this->drawers !== null && $this->access !== null) {
            foreach ($this->drawers->drawersForTenant($ctx->tenant->id) as $candidate) {
                if ($this->access->canView($ctx, $candidate)) {
                    $accessibleDrawers[] = $candidate->id;
                }
            }
        }
        [$drawer, $node] = $this->resolveTarget($ctx, $request, $raw);
        $roles = $drawer !== null ? ($this->access?->drawerRolesForContext($ctx, $drawer) ?? []) : [];

        $attributes = [
            'app:doc_drawer:attr.actor.team_ids' => $teamIds,
            'app:doc_drawer:attr.actor.member_teams' => $memberTeams,
            'app:doc_drawer:attr.actor.manager_teams' => $managerTeams,
            'app:doc_drawer:attr.actor.drawer_ids' => array_values(array_unique($accessibleDrawers)),
            'app:doc_drawer:attr.actor.drawer_roles' => $roles,
        ];
        $workspaceType = $request->workspaceType ?? ($request->context['workspaceType'] ?? null);
        $workspaceId = $request->workspaceId ?? ($request->context['workspaceId'] ?? null);
        if (is_string($workspaceType) && trim($workspaceType) !== '') {
            $attributes['app:doc_drawer:attr.workspace.type'] = trim($workspaceType);
        }
        if (is_string($workspaceId) && trim($workspaceId) !== '') {
            $attributes['app:doc_drawer:attr.workspace.id'] = trim($workspaceId);
        }
        $editorMode = $raw['editorMode'] ?? $request->context['editorMode'] ?? ($request->operationName() === 'save_revision' ? 'edit' : null);
        if (is_scalar($editorMode) && trim((string) $editorMode) !== '') {
            $attributes['app:doc_drawer:attr.editor.mode'] = trim((string) $editorMode);
        }
        if ($drawer !== null) {
            $attributes['app:doc_drawer:attr.drawer.id'] = $drawer->id;
            $attributes['app:doc_drawer:attr.drawer.key'] = $drawer->key;
            $attributes['app:doc_drawer:attr.drawer.visibility'] = $drawer->visibility;
            if ($drawer->teamId !== null && $drawer->teamId !== '') {
                $attributes['app:doc_drawer:attr.drawer.team_id'] = $drawer->teamId;
            }
            $attributes['app:doc_drawer:attr.drawer.archived'] = $drawer->archived;
            if (!isset($attributes['app:doc_drawer:attr.workspace.type'])) {
                $attributes['app:doc_drawer:attr.workspace.type'] = 'drawer';
            }
            if (!isset($attributes['app:doc_drawer:attr.workspace.id'])) {
                $attributes['app:doc_drawer:attr.workspace.id'] = $drawer->id;
            }
        }
        if ($node !== null) {
            $attributes['app:doc_drawer:attr.node.id'] = $node->id;
            $attributes['app:doc_drawer:attr.node.type'] = $node->type;
            $attributes['app:doc_drawer:attr.node.title'] = $node->title;
            $attributes['app:doc_drawer:attr.node.restricted'] = $node->restricted;
            $attributes['app:doc_drawer:attr.node.archived'] = $node->archived;
            $attributes['app:doc_drawer:attr.node.inherit_access'] = $node->inheritAccess;
            $attributes['app:doc_drawer:attr.node.access_count'] = count($node->access);
        }
        $ownerTeams = $drawer?->teamId !== null && $drawer?->teamId !== '' ? [$drawer->teamId] : [];
        $relations = [
            'app:doc_drawer:rel.manager_teams' => $managerTeams,
            'app:doc_drawer:rel.member_teams' => $memberTeams,
            'app:doc_drawer:rel.drawer_owner_teams' => $ownerTeams,
            'app:doc_drawer:rel.drawer_shared_teams' => [],
        ];
        return ['attributes' => $attributes, 'relations' => $relations];
    }

    /** @param array<string,mixed> $raw @return array{0:?DrawerDTO,1:?\TinyTickets\Dto\DrawerNodeDTO} */
    private function resolveTarget(AuthContextDTO $ctx, EvaluationContextRequestDTO $request, array $raw): array
    {
        $nodeId = null;
        $drawerId = null;
        foreach ([
            $raw['nodeId'] ?? null,
            $request->input['nodeId'] ?? null,
            $request->query['nodeId'] ?? null,
        ] as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                $nodeId = trim((string) $candidate);
                break;
            }
        }
        if ($request->objectType === 'app:doc_drawer:node' && $request->objectId !== null) {
            $nodeId ??= $request->objectId;
        }
        if ($nodeId === null && $request->objectType === 'app:doc_drawer:drawer' && $request->objectId !== null) {
            $drawerId = $request->objectId;
        }
        $path = $request->context['path'] ?? null;
        if (is_string($path)) {
            if (preg_match('#^/api/drawer/drawers/([^/]+)#', $path, $m) === 1) {
                $drawerId ??= urldecode($m[1]);
            } elseif (preg_match('#^/api/drawer/nodes/([^/]+)#', $path, $m) === 1) {
                $nodeId ??= urldecode($m[1]);
            }
        }
        foreach ([
            $raw['drawerId'] ?? null,
            $request->input['drawerId'] ?? null,
            $request->query['drawerId'] ?? null,
            $request->query['workspaceId'] ?? null,
            $request->context['workspaceId'] ?? null,
        ] as $candidate) {
            if ($drawerId === null && is_scalar($candidate) && trim((string) $candidate) !== '') {
                $drawerId = trim((string) $candidate);
                break;
            }
        }
        $node = $nodeId !== null ? $this->drawers?->findNode($ctx->tenant->id, $nodeId) : null;
        if ($node !== null) {
            $drawerId = $node->drawerId;
        }
        $drawer = null;
        if ($drawerId !== null) {
            $drawer = $this->drawers?->findDrawer($ctx->tenant->id, $drawerId) ?? $this->drawers?->findDrawerByKey($ctx->tenant->id, strtoupper($drawerId));
        }
        return [$drawer, $node];
    }
}
