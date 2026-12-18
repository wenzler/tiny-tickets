<?php

declare(strict_types=1);

namespace TinyTickets\Routing;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\RoutingRuleRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\RoutingDecisionDTO;
use TinyTickets\Dto\RoutingRuleDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\ItsmConfig;

/**
 * Deterministic rule engine for incident routing.
 *
 * Rules are evaluated in ascending order, first match wins. A rule whose
 * target group is missing or inactive is skipped so routing falls through to
 * the next rule. Supported assignment strategies: round_robin, least_load and
 * queue (no auto-assignment).
 */
final class RoutingEngine
{
    public function __construct(
        private readonly RoutingRuleRepositoryInterface $rules,
        private readonly GroupRepositoryInterface $groups,
        private readonly UserRepositoryInterface $users,
        private readonly TicketRepositoryInterface $tickets,
        private readonly ItsmConfig $config,
    ) {
    }

    public function route(TicketDTO $ticket, AuthContextDTO $actor): ?RoutingDecisionDTO
    {
        foreach ($this->rules->forTenant($ticket->tenantId) as $rule) {
            if (!$rule->active || !$this->matches($ticket, $rule)) {
                continue;
            }
            $group = $this->groups->find($ticket->tenantId, $rule->groupId);
            if ($group === null || !$group->active) {
                continue;
            }

            $members = $this->eligibleMembers($ticket->tenantId, $group);
            $assignee = null;
            // "group_default" defers to the target group's configured strategy;
            // any other value on the rule overrides the group default.
            $strategy = $rule->strategy === 'group_default' ? $group->routingStrategy : $rule->strategy;
            $explanation = sprintf('Rule "%s" routed the incident to %s.', $rule->name, $group->name);

            if ($strategy === 'round_robin' && $members !== []) {
                $index = $this->groups->claimRoundRobinIndex($ticket->tenantId, $group->id, count($members));
                $assignee = $members[$index] ?? $members[0];
                $explanation = sprintf(
                    'Rule "%s" routed the incident to %s and round robin assigned %s.',
                    $rule->name,
                    $group->name,
                    $assignee->name
                );
            } elseif ($strategy === 'least_load' && $members !== []) {
                $loads = $this->tickets->countOpenAssignedByUser($ticket->tenantId);
                usort($members, static function (UserDTO $a, UserDTO $b) use ($loads): int {
                    return [($loads[$a->id] ?? 0), $a->id] <=> [($loads[$b->id] ?? 0), $b->id];
                });
                $assignee = $members[0];
                $load = $loads[$assignee->id] ?? 0;
                $explanation = sprintf(
                    'Rule "%s" routed the incident to %s and least-load assigned %s (%d open).',
                    $rule->name,
                    $group->name,
                    $assignee->name,
                    $load
                );
            } elseif ($strategy !== 'queue') {
                $strategy = 'queue';
                $explanation = sprintf(
                    'Rule "%s" routed the incident to %s; no active eligible members were available, so it stays in the group queue.',
                    $rule->name,
                    $group->name
                );
            } else {
                $explanation = sprintf(
                    'Rule "%s" routed the incident to the %s group queue.',
                    $rule->name,
                    $group->name
                );
            }

            return new RoutingDecisionDTO(
                ruleId: $rule->id,
                ruleName: $rule->name,
                groupId: $group->id,
                assigneeId: $assignee?->id,
                strategy: $strategy,
                explanation: $explanation,
            );
        }

        return null;
    }

    /**
     * Preview which rule would match a hypothetical incident without claiming
     * a round-robin slot or changing anything.
     *
     * @param array<string, mixed> $sample
     * @return array<string, mixed>
     */
    public function preview(AuthContextDTO $actor, array $sample): array
    {
        $ticket = new TicketDTO(
            id: 'preview',
            tenantId: $actor->tenant->id,
            number: 'INC-PREVIEW',
            type: 'incident',
            title: (string) ($sample['title'] ?? ''),
            description: (string) ($sample['description'] ?? ''),
            status: 'new',
            priority: (string) ($sample['priority'] ?? 'medium'),
            impact: 'medium',
            urgency: 'medium',
            majorIncident: false,
            category: (string) ($sample['category'] ?? 'other'),
            subcategory: null,
            channel: (string) ($sample['channel'] ?? 'portal'),
            reportedById: $actor->user->id,
            assetIds: [],
            requester: new \TinyTickets\Dto\RequesterDTO(),
            groupId: null,
            assigneeId: null,
            resolutionCode: null,
            resolutionNotes: null,
            sla: new \TinyTickets\Dto\SlaDTO(),
            comments: [],
            events: [],
            version: 0,
            createdAt: '',
            updatedAt: '',
            resolvedAt: null,
            closedAt: null,
        );

        foreach ($this->rules->forTenant($actor->tenant->id) as $rule) {
            if (!$rule->active || !$this->matches($ticket, $rule)) {
                continue;
            }
            $group = $this->groups->find($actor->tenant->id, $rule->groupId);
            if ($group === null || !$group->active) {
                continue;
            }
            $effectiveStrategy = $rule->strategy === 'group_default' ? $group->routingStrategy : $rule->strategy;
            return [
                'matched' => true,
                'ruleId' => $rule->id,
                'ruleName' => $rule->name,
                'ruleOrder' => $rule->order,
                'groupId' => $group->id,
                'groupName' => $group->name,
                'strategy' => $effectiveStrategy,
                'strategyLabel' => $this->config->routingStrategyLabel($effectiveStrategy),
                'eligibleMembers' => count($this->eligibleMembers($actor->tenant->id, $group)),
            ];
        }

        return [
            'matched' => false,
            'message' => 'No active routing rule matches these values. The incident would stay in the general queue with no group or assignee.',
        ];
    }

    public function matches(TicketDTO $ticket, RoutingRuleDTO $rule): bool
    {
        $checks = [];
        if ($rule->category !== null) {
            $checks[] = $ticket->category === $rule->category;
        }
        if ($rule->priority !== null) {
            $checks[] = $ticket->priority === $rule->priority;
        }
        if ($rule->channel !== null) {
            $checks[] = $ticket->channel === $rule->channel;
        }
        if ($rule->keywords !== []) {
            $haystack = mb_strtolower($ticket->title . ' ' . $ticket->description);
            $hit = false;
            foreach ($rule->keywords as $keyword) {
                if ($keyword !== '' && mb_strpos($haystack, mb_strtolower($keyword)) !== false) {
                    $hit = true;
                    break;
                }
            }
            $checks[] = $hit;
        }

        if ($checks === []) {
            return true; // Catch-all rule.
        }
        if ($rule->match === 'any') {
            return in_array(true, $checks, true);
        }
        return !in_array(false, $checks, true);
    }

    /** @return UserDTO[] Active, eligible agents/admins who are members of the group. */
    private function eligibleMembers(string $tenantId, GroupDTO $group): array
    {
        $members = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if (!$user->active || !$user->isMemberOf($group->id)) {
                continue;
            }
            if ($this->userCanWorkTickets($user)) {
                $members[] = $user;
            }
        }
        usort($members, static fn (UserDTO $a, UserDTO $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $members;
    }

    private function userCanWorkTickets(UserDTO $user): bool
    {
        $permissions = $this->config->permissionsForRoles($user->roles);
        return in_array('*', $permissions, true) || in_array('app:tiny_tickets:tickets.update', $permissions, true);
    }
}
