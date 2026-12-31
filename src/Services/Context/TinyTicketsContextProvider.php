<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\TeamHierarchyService;

/**
 * Tiny Tickets service-desk context provider: requester/staff/agent/manager
 * flags, Service-desk roles, active ticket/queue/workflow/SLA attributes and
 * team relations.
 */
final class TinyTicketsContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly ?TeamHierarchyService $teams = null)
    {
    }

    public function id(): string { return 'app:tiny_tickets:context.service_desk'; }
    public function appId(): string { return 'tiny_tickets'; }

    public function attributes(): array
    {
        return [
            'app:tiny_tickets:attr.actor.team_ids',
            'app:tiny_tickets:attr.actor.member_teams',
            'app:tiny_tickets:attr.actor.manager_teams',
            'app:tiny_tickets:attr.actor.service_roles',
            'app:tiny_tickets:attr.actor.is_staff',
            'app:tiny_tickets:attr.actor.is_agent',
            'app:tiny_tickets:attr.actor.is_manager',
            'app:tiny_tickets:attr.actor.is_requester',
            'app:tiny_tickets:attr.actor.is_data_manager',
            'app:tiny_tickets:attr.workspace.type',
            'app:tiny_tickets:attr.workspace.id',
            'app:tiny_tickets:attr.ticket.id',
            'app:tiny_tickets:attr.ticket.status',
            'app:tiny_tickets:attr.ticket.priority',
            'app:tiny_tickets:attr.ticket.group_id',
            'app:tiny_tickets:attr.ticket.major_incident',
            'app:tiny_tickets:attr.ticket.sla_breached',
            'app:tiny_tickets:attr.ticket.sla_at_risk',
            'app:tiny_tickets:attr.ticket.requester_email',
            'app:tiny_tickets:attr.queue.id',
            'app:tiny_tickets:attr.workflow.parent_type',
            'app:tiny_tickets:attr.workflow.parent_id',
            'app:tiny_tickets:attr.approval.status',
        ];
    }

    public function relations(): array
    {
        return ['app:tiny_tickets:rel.member_teams', 'app:tiny_tickets:rel.manager_teams'];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        unset($base);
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
        $bool = static function (array $keys, bool $default = false) use ($sources): bool {
            foreach ($sources as $source) {
                foreach ($keys as $key) {
                    if (array_key_exists($key, $source)) {
                        $value = $source[$key];
                        if (is_bool($value)) {
                            return $value;
                        }
                        if (is_scalar($value)) {
                            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value;
                        }
                    }
                }
            }
            return $default;
        };

        $tc = $this->teams?->contextFor($ctx, $request->activeTeamId);
        $teamIds = array_values(array_map('strval', $tc?->teamIds ?? []));
        $memberTeams = array_values(array_map('strval', $tc?->memberTeamIds ?? []));
        $managerTeams = array_values(array_map('strval', $tc?->managedTeamIds ?? []));

        $serviceRoles = [];
        foreach (($ctx->user?->roles ?? []) as $role) {
            if (is_string($role) && str_starts_with($role, 'app:tiny_tickets:')) {
                $serviceRoles[] = $role;
            }
        }
        $staff = $ctx->canAny([
            'app:tiny_tickets:tickets.update',
            'app:tiny_tickets:tickets.viewAll',
            'app:tiny_tickets:tickets.viewGroup',
            'app:tiny_tickets:tickets.commentInternal',
            'app:tiny_tickets:major_incidents.manage',
            'app:tiny_tickets:tasks.manage',
            'app:tiny_tickets:approvals.manage',
            'app:tiny_tickets:service_requests.manage',
            'app:tiny_tickets:service_catalog.manage',
            'app:tiny_tickets:data.manage',
            'app:tiny_tickets:data.approve',
        ]);
        $agent = $ctx->canAny(['app:tiny_tickets:tickets.viewGroup', 'app:tiny_tickets:tickets.update', 'app:tiny_tickets:tickets.viewAll']);
        $manager = $ctx->canAny([
            'app:tiny_tickets:tickets.viewAll',
            'app:tiny_tickets:major_incidents.manage',
            'app:tiny_tickets:service_requests.viewAll',
            'app:tiny_tickets:data.manage',
            'app:tiny_tickets:data.approve',
        ]);
        $dataManager = $ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']);

        $objectType = (string) ($request->objectType ?? '');
        $ticketId = $pick(['ticketId', 'ticket_id']);
        if ($ticketId === '' && in_array($objectType, ['app:tiny_tickets:ticket', 'app:tiny_tickets:major_incident', 'ticket', 'incident'], true)) {
            $ticketId = (string) ($request->objectId ?? '');
        }
        if ($ticketId === '' && in_array($request->workspaceType, ['ticket', 'incident', 'service_desk'], true)) {
            $ticketId = (string) ($request->workspaceId ?? '');
        }
        $ticketStatus = $pick(['ticketStatus', 'ticket_status', 'status']);
        $ticketPriority = $pick(['ticketPriority', 'ticket_priority', 'priority']);
        $groupId = $pick(['groupId', 'group_id', 'supportGroupId', 'support_group_id', 'queueId', 'queue_id']);
        $requesterEmail = $pick(['requesterEmail', 'requester_email']);
        $major = $bool(['majorIncident', 'major_incident'], false);
        $sla = is_array($raw['sla'] ?? null) ? $raw['sla'] : (is_array($raw['slaState'] ?? null) ? $raw['slaState'] : []);
        $breached = $bool(['breached', 'slaBreached', 'sla_breached'], (bool) ($sla['breached'] ?? false));
        $atRisk = $bool(['atRisk', 'slaAtRisk', 'sla_at_risk'], (bool) ($sla['atRisk'] ?? false));
        $parentType = $pick(['parentType', 'parent_type']);
        $parentId = $pick(['parentId', 'parent_id']);
        $approvalStatus = $pick(['approvalStatus', 'approval_status']);

        $attributes = [
            'app:tiny_tickets:attr.actor.team_ids' => $teamIds,
            'app:tiny_tickets:attr.actor.member_teams' => $memberTeams,
            'app:tiny_tickets:attr.actor.manager_teams' => $managerTeams,
            'app:tiny_tickets:attr.actor.service_roles' => $serviceRoles,
            'app:tiny_tickets:attr.actor.is_staff' => $staff,
            'app:tiny_tickets:attr.actor.is_agent' => $agent,
            'app:tiny_tickets:attr.actor.is_manager' => $manager,
            'app:tiny_tickets:attr.actor.is_requester' => !$staff,
            'app:tiny_tickets:attr.actor.is_data_manager' => $dataManager,
            'app:tiny_tickets:attr.ticket.major_incident' => $major,
            'app:tiny_tickets:attr.ticket.sla_breached' => $breached,
            'app:tiny_tickets:attr.ticket.sla_at_risk' => $atRisk,
        ];
        if ($ticketId !== '') $attributes['app:tiny_tickets:attr.ticket.id'] = $ticketId;
        if ($ticketStatus !== '') $attributes['app:tiny_tickets:attr.ticket.status'] = $ticketStatus;
        if ($ticketPriority !== '') $attributes['app:tiny_tickets:attr.ticket.priority'] = $ticketPriority;
        if ($requesterEmail !== '') $attributes['app:tiny_tickets:attr.ticket.requester_email'] = strtolower($requesterEmail);
        if ($groupId !== '') {
            $attributes['app:tiny_tickets:attr.ticket.group_id'] = $groupId;
            $attributes['app:tiny_tickets:attr.queue.id'] = $groupId;
        }
        if ($parentType !== '') $attributes['app:tiny_tickets:attr.workflow.parent_type'] = $parentType;
        if ($parentId !== '') $attributes['app:tiny_tickets:attr.workflow.parent_id'] = $parentId;
        if ($approvalStatus !== '') $attributes['app:tiny_tickets:attr.approval.status'] = $approvalStatus;

        $workspaceType = $request->workspaceType ?? ($request->context['workspaceType'] ?? null);
        $workspaceId = $request->workspaceId ?? ($request->context['workspaceId'] ?? null);
        if (is_string($workspaceType) && trim($workspaceType) !== '') {
            $attributes['app:tiny_tickets:attr.workspace.type'] = trim($workspaceType);
        }
        if (is_string($workspaceId) && trim($workspaceId) !== '') {
            $attributes['app:tiny_tickets:attr.workspace.id'] = trim($workspaceId);
        }

        return [
            'attributes' => $attributes,
            'relations' => [
                'app:tiny_tickets:rel.member_teams' => $memberTeams,
                'app:tiny_tickets:rel.manager_teams' => $managerTeams,
            ],
        ];
    }
}
