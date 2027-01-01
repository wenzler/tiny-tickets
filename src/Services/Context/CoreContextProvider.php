<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\TeamHierarchyService;

/**
 * Core identity/admin/platform/integration context provider (#150):
 * platform/master/tenant administrator flags, token/grant/on-behalf-of,
 * delegated-app/actorless, read-only/environment, workspace and team context.
 */
final class CoreContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly ?TeamHierarchyService $teams = null)
    {
    }

    public function id(): string { return 'core:context.platform'; }
    public function appId(): string { return 'core'; }

    public function attributes(): array
    {
        return [
            'core.attr.actor.team_ids',
            'core.attr.actor.member_teams',
            'core.attr.actor.manager_teams',
            'core.attr.actor.platform_admin',
            'core.attr.actor.master_admin',
            'core.attr.actor.tenant_admin',
            'core.attr.actor.token_auth',
            'core.attr.actor.is_actorless',
            'core.attr.actor.subject',
            'core.attr.actor.delegated_app',
            'core.attr.environment.is_read_only',
            'core.attr.environment.tenant_slug',
            'core.attr.admin.workspace_type',
            'core.attr.admin.workspace_id',
        ];
    }

    public function relations(): array
    {
        return ['core.rel.member_teams', 'core.rel.manager_teams'];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        $raw = is_array($request->object) ? $request->object : [];
        $input = is_array($request->input) ? $request->input : [];
        $query = is_array($request->query) ? $request->query : [];
        $context = is_array($request->context) ? $request->context : [];
        $sources = [$raw, $input, $query, $context];
        $pick = static function (array $keys) use ($sources): string {
            foreach ($sources as $source) {
                foreach ($keys as $key) {
                    $value = $source[$key] ?? null;
                    if (is_scalar($value) && trim((string) $value) !== '') {
                        return trim((string) $value);
                    }
                }
            }
            return '';
        };
        $tc = $this->teams?->contextFor($ctx, $request->activeTeamId);
        $teamIds = array_values(array_map('strval', $tc?->teamIds ?? []));
        $memberTeams = array_values(array_map('strval', $tc?->memberTeamIds ?? []));
        $managerTeams = array_values(array_map('strval', $tc?->managedTeamIds ?? []));

        $workspaceType = $pick(['workspaceType', 'workspace_type']);
        if ($workspaceType === '') {
            $workspaceType = (string) ($request->workspaceType ?? '');
        }
        $workspaceId = $pick(['workspaceId', 'workspace_id']);
        if ($workspaceId === '') {
            $workspaceId = (string) ($request->workspaceId ?? '');
        }
        $onBehalf = $pick(['onBehalfOf', 'on_behalf_of', 'subject']);
        if ($onBehalf === '') {
            $onBehalf = (string) ($ctx->callingApp ?? '');
        }

        unset($base);
        return [
            'attributes' => [
                'core.attr.actor.team_ids' => $teamIds,
                'core.attr.actor.member_teams' => $memberTeams,
                'core.attr.actor.manager_teams' => $managerTeams,
                'core.attr.actor.platform_admin' => $ctx->isPlatformAdmin(),
                'core.attr.actor.master_admin' => $ctx->isMasterAdmin(),
                'core.attr.actor.tenant_admin' => $ctx->hasTenantAdminGrant($ctx->tenant->id),
                'core.attr.actor.token_auth' => $ctx->isTokenAuth(),
                'core.attr.actor.is_actorless' => $ctx->isActorless(),
                'core.attr.actor.subject' => $onBehalf,
                'core.attr.actor.delegated_app' => (string) ($ctx->callingApp ?? ''),
                'core.attr.environment.is_read_only' => false,
                'core.attr.environment.tenant_slug' => (string) $ctx->tenant->slug,
                'core.attr.admin.workspace_type' => $workspaceType,
                'core.attr.admin.workspace_id' => $workspaceId,
            ],
            'relations' => [
                'core.rel.member_teams' => $memberTeams,
                'core.rel.manager_teams' => $managerTeams,
            ],
        ];
    }
}
