<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\ServiceRequestRepositoryInterface;
use TinyTickets\Contracts\SlaAlertRepositoryInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\SlaAlertDTO;
use TinyTickets\Dto\SlaDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Idempotent near-breach/breach detection for incidents, service requests and
 * changes. Each entity/clock/threshold combination is recorded once in
 * sla_alerts.json (so repeated cron runs do not spam), and staff escalation
 * pointers are queued through NotificationService into the outbox.
 */
final class SlaAlertService
{
    public function __construct(
        private readonly SlaAlertRepositoryInterface $alerts,
        private readonly SlaService $sla,
        private readonly TicketRepositoryInterface $tickets,
        private readonly ServiceRequestRepositoryInterface $serviceRequests,
        private readonly ChangeRepositoryInterface $changes,
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly TenantRepositoryInterface $tenants,
        private readonly NotificationService $notifications,
        private readonly ItsmConfig $config,
        private readonly AssetRepositoryInterface $assets,
    ) {
    }

    /**
     * @return array{tenantId:string,checked:int,created:int,skipped:int,alerts:array<int,array<string,mixed>>}
     */
    public function checkTenant(string $tenantId, bool $dryRun = false): array
    {
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw new \RuntimeException('Tenant not found: ' . $tenantId);
        }
        $now = Dates::now();
        $existing = [];
        foreach ($this->alerts->forTenant($tenantId) as $alert) {
            $existing[$alert->key()] = true;
        }
        $usersById = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $usersById[$user->id] = $user;
        }
        $groupsById = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $groupsById[$group->id] = $group;
        }
        $assetsById = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            $assetsById[$asset->id] = $asset;
        }
        $created = [];
        $skipped = 0;
        $checked = 0;

        $process = function (string $entityType, string $entityId, string $reference, array $state, ?string $assigneeId, ?string $groupId, array $extra = []) use (
            $tenant, $tenantId, $now, &$existing, &$created, &$skipped, &$checked, $dryRun, $usersById, $groupsById
        ): void {
            $checked++;
            $candidates = [];
            if (!empty($state['responseBreached'])) {
                $candidates[] = ['response', 'breach'];
            } elseif (!empty($state['responseAtRisk'])) {
                $candidates[] = ['response', 'near_breach'];
            }
            if (!empty($state['resolutionBreached'])) {
                $candidates[] = ['resolution', 'breach'];
            } elseif (!empty($state['resolutionAtRisk'])) {
                $candidates[] = ['resolution', 'near_breach'];
            }
            foreach ($candidates as [$clock, $threshold]) {
                $key = $entityType . ':' . $entityId . ':' . $clock . ':' . $threshold;
                if (isset($existing[$key])) {
                    $skipped++;
                    continue;
                }
                $alert = new SlaAlertDTO(
                    id: Ids::new('slaal'),
                    tenantId: $tenantId,
                    entityType: $entityType,
                    entityId: $entityId,
                    reference: $reference,
                    clock: $clock,
                    threshold: $threshold,
                    details: [
                        'status' => $extra['status'] ?? '',
                        'dueAt' => $clock === 'response' ? ($state['responseDueAt'] ?? '') : ($state['resolutionDueAt'] ?? ''),
                        'remainingMs' => $clock === 'response' ? ($state['responseRemainingMs'] ?? 0) : ($state['resolutionRemainingMs'] ?? 0),
                        'paused' => (bool) ($state['paused'] ?? false),
                        'policySource' => $state['policySource'] ?? '',
                        'calendarName' => $state['calendarName'] ?? null,
                    ],
                    outboxMessageId: null,
                    triggeredAt: $now,
                );
                if (!$dryRun) {
                    $message = null;
                    $recipient = $this->recipientFor($tenant, $entityType, $assigneeId, $groupId, $usersById, $groupsById, $extra);
                    if ($recipient['email'] !== '') {
                        $kind = $threshold === 'breach' ? 'sla_breach' : 'sla_near_breach';
                        $headline = $threshold === 'breach'
                            ? sprintf('SLA breach: %s %s clock', $this->entityTypeLabel($entityType), $clock)
                            : sprintf('SLA near breach: %s %s clock', $this->entityTypeLabel($entityType), $clock);
                        $intro = $threshold === 'breach'
                            ? sprintf('%s %s has passed its %s target due time.', ucfirst($this->entityTypeLabel($entityType)), $reference, $clock)
                            : sprintf('%s %s is approaching its %s target due time.', ucfirst($this->entityTypeLabel($entityType)), $reference, $clock);
                        $message = $this->notifications->queueSlaAlert(
                            $tenant,
                            $entityType,
                            $entityId,
                            $reference,
                            $kind,
                            $headline,
                            $intro,
                            $recipient['email'],
                            $recipient['name'],
                            $recipient['groupId']
                        );
                    }
                    if ($message !== null) {
                        $alert->outboxMessageId = $message->id;
                    }
                    $this->alerts->save($alert);
                }
                $existing[$key] = true;
                $row = $alert->toArray();
                $row['dryRun'] = $dryRun;
                $created[] = $row;
            }
        };

        foreach ($this->tickets->search(new TicketFilterDTO(tenantId: $tenantId, scope: 'all'), 0, 1_000_000)->items as $ticket) {
            if (!in_array($ticket->status, $this->config->activeStatuses(), true)) {
                continue;
            }
            $state = $this->sla->describe($ticket->sla, $ticket, $now);
            $process('ticket', $ticket->id, $ticket->number, $state, $ticket->assigneeId, $ticket->groupId, ['status' => $ticket->status]);
        }
        foreach ($this->serviceRequests->forTenant($tenantId) as $request) {
            if (!in_array($request->status, ['new', 'approved', 'in_progress'], true) || $request->sla === null) {
                continue;
            }
            $state = $this->sla->describeRequest($request->sla, $request->status, $now, $tenantId);
            $process('service_request', $request->id, $request->reference, $state, $request->assigneeId, $request->supportGroupId, ['status' => $request->status]);
        }
        foreach ($this->changes->forTenant($tenantId) as $change) {
            if (!in_array($change->status, ['draft', 'submitted', 'approved', 'in_progress'], true) || $change->sla === null) {
                continue;
            }
            $state = $this->sla->describeChange($change->sla, $change->status, $now, $tenantId);
            $groupId = null;
            foreach ($change->assetIds as $assetId) {
                $asset = $assetsById[$assetId] ?? null;
                if ($asset !== null && $asset->supportGroupId !== null) {
                    $groupId = $asset->supportGroupId;
                    break;
                }
            }
            $process('change', $change->id, $change->reference, $state, null, $groupId, ['status' => $change->status]);
        }

        return ['tenantId' => $tenantId, 'checked' => $checked, 'created' => count($created), 'skipped' => $skipped, 'alerts' => $created];
    }

    /** @return array<string, array{tenantId:string,checked:int,created:int,skipped:int,alerts:array<int,array<string,mixed>>}> */
    public function checkAll(bool $dryRun = false, string $tenantFilter = ''): array
    {
        $filter = trim($tenantFilter);
        $out = [];
        foreach ($this->tenants->all() as $tenant) {
            if ($filter !== '' && $tenant->id !== $filter && $tenant->slug !== $filter) {
                continue;
            }
            $out[$tenant->slug] = $this->checkTenant($tenant->id, $dryRun);
        }
        return $out;
    }

    /** @return array{items:array<int,array<string,mixed>>,total:int,counts:array<string,int>} */
    public function listApi(AuthContextDTO $ctx, array $params = []): array
    {
        if (!$ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:reports.view'])) {
            throw HttpException::forbidden('You do not have permission to view SLA alerts.');
        }
        $all = $this->alerts->forTenant($ctx->tenant->id);
        $counts = ['total' => count($all), 'near_breach' => 0, 'breach' => 0, 'response' => 0, 'resolution' => 0];
        foreach ($all as $alert) {
            $counts[$alert->threshold] = ($counts[$alert->threshold] ?? 0) + 1;
            $counts[$alert->clock] = ($counts[$alert->clock] ?? 0) + 1;
        }
        $limit = max(1, min(500, Input::int($params['limit'] ?? 200, 200) ?? 200));
        $items = [];
        foreach (array_slice($all, 0, $limit) as $alert) {
            $row = $alert->toArray();
            $row['entityTypeLabel'] = $this->entityTypeLabel($alert->entityType);
            $row['clockLabel'] = ucfirst($alert->clock);
            $row['thresholdLabel'] = $alert->threshold === 'breach' ? 'Breach' : 'Near breach';
            $items[] = $row;
        }
        return ['items' => $items, 'total' => count($all), 'counts' => $counts];
    }

    /** @param array<string, UserDTO> $usersById @param array<string, GroupDTO> $groupsById @param array<string, mixed> $extra */
    private function recipientFor(TenantDTO $tenant, string $entityType, ?string $assigneeId, ?string $groupId, array $usersById, array $groupsById, array $extra): array
    {
        $empty = ['email' => '', 'name' => '', 'groupId' => $groupId];
        if ($assigneeId !== null && isset($usersById[$assigneeId])) {
            $user = $usersById[$assigneeId];
            $email = strtolower(trim($user->email));
            if ($user->active && Input::isEmail($email)) {
                return ['email' => $email, 'name' => $user->name, 'groupId' => $groupId];
            }
        }
        if ($groupId !== null && isset($groupsById[$groupId]) && $groupsById[$groupId]->active) {
            $group = $groupsById[$groupId];
            $email = strtolower(trim((string) $group->email));
            if (Input::isEmail($email)) {
                return ['email' => $email, 'name' => $group->name, 'groupId' => $groupId];
            }
        }
        if ($entityType === 'service_request' && $assigneeId === null && $groupId === null) {
            return $empty;
        }
        $email = strtolower(trim((string) ($tenant->supportEmail ?? '')));
        if (Input::isEmail($email)) {
            return ['email' => $email, 'name' => $tenant->name, 'groupId' => $groupId];
        }
        return $empty;
    }

    private function entityTypeLabel(string $entityType): string
    {
        return match ($entityType) {
            'service_request' => 'service request',
            'change' => 'change',
            default => 'incident',
        };
    }
}
