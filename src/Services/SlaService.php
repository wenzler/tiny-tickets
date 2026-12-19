<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Dto\SlaCalendarDTO;
use TinyTickets\Dto\SlaDTO;
use TinyTickets\Dto\SlaPolicyDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Unified service level clock calculations across incidents, service requests
 * and changes.
 *
 * Policy:
 *  - Incident targets resolve contract entitlement override -> service/CI SLA
 *    matrix (first linked CI with a matrix row) -> default priority SLA.
 *  - Service requests and changes use the tenant SLA policy maps (response /
 *    fulfilment by priority; implementation by change type).
 *  - Due dates are calculated through the effective business calendar
 *    (contract -> CI/service -> support group -> tenant default -> 24/7).
 *  - Response stops at the first public agent reply (or resolving); on-hold and
 *    configured pause statuses pause only the resolution clock and add paused
 *    duration back; reopen adds waiting time back; priority changes recalculate
 *    due dates from creation while preserving paused time. Cancelled records
 *    never count as SLA breaches.
 */
final class SlaService
{
    public function __construct(
        private readonly ItsmConfig $config,
        private readonly ?SlaCalendarService $calendars = null,
        private readonly ?SlaPolicyService $policies = null,
        private readonly ?SlaLevelService $levels = null,
        private readonly ?AssetRepositoryInterface $assets = null,
    ) {
    }

    /**
     * @param array{responseMinutes?:?int,resolutionMinutes?:?int}|null $override contract entitlement override
     */
    public function initial(
        string $priority,
        string $now,
        ?array $override = null,
        ?string $tenantId = null,
        ?string $contractId = null,
        array $assetIds = [],
        ?string $groupId = null
    ): SlaDTO {
        if ($tenantId === null || $tenantId === '') {
            $targets = $this->targets($priority, $override);
            $source = $this->overrideApplied($override) ? 'contract' : 'priority_sla';
            return new SlaDTO(
                responseTargetMinutes: $targets['responseMinutes'],
                resolutionTargetMinutes: $targets['resolutionMinutes'],
                responseDueAt: Dates::addMinutes($now, $targets['responseMinutes']),
                resolutionDueAt: Dates::addMinutes($now, $targets['resolutionMinutes']),
                policySource: $source,
            );
        }
        $policy = $this->resolveIncidentTargets($tenantId, $priority, $override, $assetIds);
        $calendar = $this->calendars?->resolveForEntity($tenantId, $contractId, $assetIds, $groupId);
        $meta = $this->calendarMeta($calendar, $policy['source']);
        return new SlaDTO(
            responseTargetMinutes: $policy['responseMinutes'],
            resolutionTargetMinutes: $policy['resolutionMinutes'],
            responseDueAt: $this->addWorking($now, $policy['responseMinutes'], $calendar),
            resolutionDueAt: $this->addWorking($now, $policy['resolutionMinutes'], $calendar),
            calendarId: $meta['calendarId'],
            calendarName: $meta['calendarName'],
            calendarTimezone: $meta['calendarTimezone'],
            policySource: $meta['policySource'],
        );
    }

    public function initialRequest(
        string $tenantId,
        string $priority,
        string $now,
        ?string $contractId = null,
        array $assetIds = [],
        ?string $groupId = null
    ): SlaDTO {
        $policy = $this->policyFor($tenantId);
        $response = $policy->requestResponseMinutes[$priority] ?? SlaPolicyService::DEFAULT_REQUEST_RESPONSE[$priority] ?? 240;
        $fulfilment = $policy->requestFulfilmentMinutes[$priority] ?? SlaPolicyService::DEFAULT_REQUEST_FULFILMENT[$priority] ?? 1440;
        $calendar = $this->calendars?->resolveForEntity($tenantId, $contractId, $assetIds, $groupId);
        $meta = $this->calendarMeta($calendar, 'service_request_policy');
        return new SlaDTO(
            responseTargetMinutes: $response,
            resolutionTargetMinutes: $fulfilment,
            responseDueAt: $this->addWorking($now, $response, $calendar),
            resolutionDueAt: $this->addWorking($now, $fulfilment, $calendar),
            calendarId: $meta['calendarId'],
            calendarName: $meta['calendarName'],
            calendarTimezone: $meta['calendarTimezone'],
            policySource: $meta['policySource'],
        );
    }

    public function initialChange(
        string $tenantId,
        string $changeType,
        string $now,
        ?string $contractId = null,
        array $assetIds = [],
        ?string $groupId = null
    ): SlaDTO {
        $policy = $this->policyFor($tenantId);
        $implementation = $policy->changeImplementationMinutes[$changeType] ?? SlaPolicyService::DEFAULT_CHANGE_IMPLEMENTATION[$changeType] ?? 4320;
        $calendar = $this->calendars?->resolveForEntity($tenantId, $contractId, $assetIds, $groupId);
        $meta = $this->calendarMeta($calendar, 'change_policy');
        return new SlaDTO(
            responseTargetMinutes: 0,
            resolutionTargetMinutes: $implementation,
            responseDueAt: '',
            resolutionDueAt: $this->addWorking($now, $implementation, $calendar),
            calendarId: $meta['calendarId'],
            calendarName: $meta['calendarName'],
            calendarTimezone: $meta['calendarTimezone'],
            policySource: $meta['policySource'],
        );
    }

    /** @return array{pause_statuses:string[],first_response_statuses:string[],done_statuses:string[],cancel_statuses:string[]} */
    public function requestClockOptions(string $tenantId): array
    {
        $policy = $this->policyFor($tenantId);
        return [
            'pause_statuses' => $policy->requestPauseStatuses,
            'first_response_statuses' => ['approved', 'in_progress', 'fulfilled'],
            'done_statuses' => ['fulfilled'],
            'cancel_statuses' => ['rejected', 'cancelled'],
        ];
    }

    /** @return array{pause_statuses:string[],first_response_statuses:string[],done_statuses:string[],cancel_statuses:string[]} */
    public function changeClockOptions(string $tenantId): array
    {
        $policy = $this->policyFor($tenantId);
        return [
            'pause_statuses' => $policy->changePauseStatuses,
            'first_response_statuses' => ['approved', 'in_progress'],
            'done_statuses' => ['completed', 'failed'],
            'cancel_statuses' => ['cancelled', 'rejected'],
        ];
    }

    public function recalculateRequest(SlaDTO $sla, string $tenantId, string $priority, string $createdAt, string $now, ?string $contractId, array $assetIds, ?string $groupId): void
    {
        $policy = $this->policyFor($tenantId);
        $response = $policy->requestResponseMinutes[$priority] ?? SlaPolicyService::DEFAULT_REQUEST_RESPONSE[$priority] ?? 240;
        $fulfilment = $policy->requestFulfilmentMinutes[$priority] ?? SlaPolicyService::DEFAULT_REQUEST_FULFILMENT[$priority] ?? 1440;
        $calendar = $this->calendars?->resolveForEntity($tenantId, $contractId, $assetIds, $groupId);
        $this->recalculateClockTargets($sla, $response, $fulfilment, $createdAt, $now, $calendar, 'service_request_policy');
    }

    public function recalculateChange(SlaDTO $sla, string $tenantId, string $changeType, string $createdAt, string $now, ?string $contractId, array $assetIds): void
    {
        $policy = $this->policyFor($tenantId);
        $implementation = $policy->changeImplementationMinutes[$changeType] ?? SlaPolicyService::DEFAULT_CHANGE_IMPLEMENTATION[$changeType] ?? 4320;
        $calendar = $this->calendars?->resolveForEntity($tenantId, $contractId, $assetIds, null);
        $this->recalculateClockTargets($sla, 0, $implementation, $createdAt, $now, $calendar, 'change_policy');
    }

    /** Stop the response clock at the first public agent reply. */
    public function recordFirstResponse(TicketDTO|SlaDTO $ticket, string $now): bool
    {
        $sla = $ticket instanceof TicketDTO ? $ticket->sla : $ticket;
        if ($sla->firstResponseAt !== null) {
            return false;
        }
        $sla->firstResponseAt = $now;
        return true;
    }

    /**
     * Recalculate SLA targets after impact, urgency or the major flag changes priority.
     *
     * @param array{responseMinutes?:?int,resolutionMinutes?:?int}|null $override
     */
    public function onPriorityChanged(TicketDTO $ticket, string $newPriority, string $now, ?array $override = null): void
    {
        $sla = $ticket->sla;
        $targets = $this->resolveIncidentTargets($ticket->tenantId, $newPriority, $override, $ticket->assetIds);
        $calendar = $this->calendars?->resolveForEntity($ticket->tenantId, $ticket->contractId, $ticket->assetIds, $ticket->groupId);
        $meta = $this->calendarMeta($calendar, $targets['source']);
        $sla->responseTargetMinutes = $targets['responseMinutes'];
        $sla->resolutionTargetMinutes = $targets['resolutionMinutes'];
        $sla->calendarId = $meta['calendarId'];
        $sla->calendarName = $meta['calendarName'];
        $sla->calendarTimezone = $meta['calendarTimezone'];
        $sla->policySource = $meta['policySource'];

        if ($sla->firstResponseAt === null) {
            $sla->responseDueAt = $this->addWorking($ticket->createdAt, $targets['responseMinutes'], $calendar);
        }

        $baseDue = $this->addWorking($ticket->createdAt, $targets['resolutionMinutes'], $calendar);
        if ($sla->pausedAt !== null) {
            // Fold the pause time elapsed so far into the stored due date and
            // accumulated pause counter, then restart the pause window at "now".
            $elapsed = max(0, Dates::diffMs($sla->pausedAt, $now));
            $sla->pausedMs += $elapsed;
            $sla->resolutionDueAt = Dates::addMilliseconds($baseDue, $sla->pausedMs);
            $this->refreshOpenPauseHistory($sla, $now, $elapsed);
            $sla->pausedAt = $now;
        } else {
            $sla->resolutionDueAt = Dates::addMilliseconds($baseDue, $sla->pausedMs);
        }
    }

    /**
     * Apply SLA side effects for an incident workflow transition. Call after
     * `$ticket->status` has been updated to `$to`.
     */
    public function onTransition(TicketDTO $ticket, string $from, string $to, string $now): void
    {
        $sla = $ticket->sla;
        $policy = $this->policyFor($ticket->tenantId);
        $pauseStatuses = array_values(array_unique(array_merge(['on_hold'], $policy->incidentPauseStatuses)));
        $wasPaused = $sla->pausedAt !== null;
        $willPause = in_array($to, $pauseStatuses, true);

        if ($willPause && !$wasPaused) {
            $this->startPause($sla, $to, $now);
            $ticket->events[] = new TimelineEventDTO(
                Ids::new('evt'),
                'sla_paused',
                $now,
                null,
                null,
                TimelineEventDTO::VISIBILITY_INTERNAL,
                sprintf('SLA clock paused (%s).', $this->config->statusLabel($to)),
                ['status' => $to]
            );
            return;
        }
        if ($wasPaused && !$willPause) {
            $pausedFor = $this->endPause($sla, $now);
            $ticket->events[] = new TimelineEventDTO(
                Ids::new('evt'),
                'sla_resumed',
                $now,
                null,
                null,
                TimelineEventDTO::VISIBILITY_INTERNAL,
                'SLA clock resumed; paused time added to the resolution due date.',
                ['from' => $from, 'to' => $to, 'pausedMs' => $pausedFor]
            );
        }

        if ($to === 'resolved') {
            $sla->resolvedAt = $now;
            if ($sla->firstResponseAt === null) {
                $sla->firstResponseAt = $now;
            }
            return;
        }

        if ($to === 'closed') {
            if ($sla->resolvedAt === null) {
                $sla->resolvedAt = $now;
                if ($sla->firstResponseAt === null) {
                    $sla->firstResponseAt = $now;
                }
            }
            return;
        }

        if ($to === 'cancelled') {
            $sla->pausedAt = null;
            return;
        }

        // Reopening a Resolved or Closed incident: add the time spent waiting
        // for the requester back to the resolution clock.
        if (in_array($from, ['resolved', 'closed'], true) && !in_array($to, ['resolved', 'closed', 'cancelled'], true)) {
            $wasResolvedAt = $sla->resolvedAt ?? $ticket->resolvedAt;
            if ($wasResolvedAt !== null) {
                $waiting = max(0, Dates::diffMs($wasResolvedAt, $now));
                $sla->resolutionDueAt = Dates::addMilliseconds($sla->resolutionDueAt, $waiting);
            }
            $sla->resolvedAt = null;
            $sla->pausedAt = null;
        }
    }

    /**
     * Generic pause/response/completion transition for service requests and
     * changes. Returns flags so callers can append timeline events.
     *
     * @param array{pause_statuses?:string[],first_response_statuses?:string[],done_statuses?:string[],cancel_statuses?:string[]} $options
     * @return array{paused:bool,resumed:bool,pausedMs:int}
     */
    public function onClockTransition(SlaDTO $sla, string $from, string $to, string $now, array $options = []): array
    {
        $pauseStatuses = $options['pause_statuses'] ?? [];
        $firstResponseStatuses = $options['first_response_statuses'] ?? [];
        $doneStatuses = $options['done_statuses'] ?? [];
        $cancelStatuses = $options['cancel_statuses'] ?? [];
        $paused = false;
        $resumed = false;
        $pausedFor = 0;
        $wasPaused = $sla->pausedAt !== null;
        $willPause = in_array($to, $pauseStatuses, true)
            && !in_array($to, $doneStatuses, true)
            && !in_array($to, $cancelStatuses, true);
        if ($willPause && !$wasPaused) {
            $this->startPause($sla, $to, $now);
            $paused = true;
        } elseif (!$willPause && $wasPaused) {
            $pausedFor = $this->endPause($sla, $now);
            $resumed = true;
            $pausedFor = $pausedFor;
        }
        if (in_array($to, $firstResponseStatuses, true) && $sla->firstResponseAt === null) {
            $sla->firstResponseAt = $now;
        }
        if (in_array($to, $doneStatuses, true)) {
            if ($sla->firstResponseAt === null) {
                $sla->firstResponseAt = $now;
            }
            $sla->resolvedAt = $now;
        } elseif (in_array($to, $cancelStatuses, true)) {
            $sla->pausedAt = null;
        } elseif ((in_array($from, $doneStatuses, true) || in_array($from, $cancelStatuses, true)) && !in_array($to, $doneStatuses, true) && !in_array($to, $cancelStatuses, true)) {
            $sla->resolvedAt = null;
        }
        return ['paused' => $paused, 'resumed' => $resumed, 'pausedMs' => $pausedFor];
    }

    /** @param array{cancel_statuses?:string[],done_statuses?:string[]} $options */
    public function recalculateClockTargets(SlaDTO $sla, int $responseMinutes, int $resolutionMinutes, string $createdAt, string $now, ?SlaCalendarDTO $calendar, string $policySource, array $options = []): void
    {
        $sla->responseTargetMinutes = $responseMinutes;
        $sla->resolutionTargetMinutes = $resolutionMinutes;
        $meta = $this->calendarMeta($calendar, $policySource);
        $sla->calendarId = $meta['calendarId'];
        $sla->calendarName = $meta['calendarName'];
        $sla->calendarTimezone = $meta['calendarTimezone'];
        $sla->policySource = $meta['policySource'];
        if ($responseMinutes > 0 && $sla->firstResponseAt === null) {
            $sla->responseDueAt = $this->addWorking($createdAt, $responseMinutes, $calendar);
        }
        $baseDue = $this->addWorking($createdAt, $resolutionMinutes, $calendar);
        if ($sla->pausedAt !== null) {
            $elapsed = max(0, Dates::diffMs($sla->pausedAt, $now));
            $sla->pausedMs += $elapsed;
            $sla->resolutionDueAt = Dates::addMilliseconds($baseDue, $sla->pausedMs);
            $this->refreshOpenPauseHistory($sla, $now, $elapsed);
            $sla->pausedAt = $now;
        } else {
            $sla->resolutionDueAt = Dates::addMilliseconds($baseDue, $sla->pausedMs);
        }
    }

    /**
     * Presentation-ready incident SLA state for API responses.
     *
     * @return array<string, mixed>
     */
    public function describe(SlaDTO $sla, TicketDTO $ticket, ?string $now = null): array
    {
        $now ??= Dates::now();
        $thresholdPercent = $this->policyFor($ticket->tenantId)->nearBreachPercent;
        $state = $this->describeInternal($sla, $ticket->status === 'cancelled', $now, $thresholdPercent);
        return $state;
    }

    public function describeRequest(SlaDTO $sla, string $status, string $now, string $tenantId): array
    {
        $thresholdPercent = $this->policyFor($tenantId)->nearBreachPercent;
        return $this->describeInternal($sla, in_array($status, ['rejected', 'cancelled'], true), $now, $thresholdPercent, in_array($status, ['fulfilled'], true));
    }

    public function describeChange(SlaDTO $sla, string $status, string $now, string $tenantId): array
    {
        $thresholdPercent = $this->policyFor($tenantId)->nearBreachPercent;
        return $this->describeInternal($sla, in_array($status, ['cancelled', 'rejected'], true), $now, $thresholdPercent, in_array($status, ['completed', 'failed'], true));
    }

    /** True when the incident has missed either SLA, ignoring Cancelled tickets. */
    public function isBreached(TicketDTO $ticket, ?string $now = null): bool
    {
        return (bool) $this->describe($ticket->sla, $ticket, $now)['breached'];
    }

    // ---------------------------------------------------------------------

    /**
     * @param array{responseMinutes?:?int,resolutionMinutes?:?int}|null $override
     * @return array{responseMinutes:int,resolutionMinutes:int,source:string}
     */
    private function resolveIncidentTargets(string $tenantId, string $priority, ?array $override, array $assetIds): array
    {
        $defaults = $this->targets($priority, null);
        $matrix = $this->matrixTargets($tenantId, $assetIds);
        $response = $matrix['responseMinutes'] ?? $defaults['responseMinutes'];
        $resolution = $matrix['resolutionMinutes'] ?? $defaults['resolutionMinutes'];
        $source = $matrix !== null ? 'service_ci_matrix' : 'priority_sla';
        if (is_array($override)) {
            $overrideResponse = isset($override['responseMinutes']) ? (int) $override['responseMinutes'] : 0;
            $overrideResolution = isset($override['resolutionMinutes']) ? (int) $override['resolutionMinutes'] : 0;
            if ($overrideResponse > 0) {
                $response = $overrideResponse;
                $source = 'contract';
            }
            if ($overrideResolution > 0) {
                $resolution = $overrideResolution;
                $source = 'contract';
            }
        }
        return ['responseMinutes' => $response, 'resolutionMinutes' => $resolution, 'source' => $source];
    }

    /** @return array{responseMinutes:int,resolutionMinutes:int}|null */
    private function matrixTargets(string $tenantId, array $assetIds): ?array
    {
        if ($this->levels === null || $this->assets === null || $assetIds === []) {
            return null;
        }
        foreach ($assetIds as $assetId) {
            $asset = $this->assets->find($tenantId, $assetId);
            if ($asset === null) {
                continue;
            }
            $level = $this->levels->findFor($tenantId, $asset->criticality, $asset->environment);
            if ($level !== null) {
                return ['responseMinutes' => $level->responseMinutes, 'resolutionMinutes' => $level->resolutionMinutes];
            }
        }
        return null;
    }

    /**
     * @param array{responseMinutes?:?int,resolutionMinutes?:?int}|null $override
     * @return array{responseMinutes:int,resolutionMinutes:int}
     */
    private function targets(string $priority, ?array $override): array
    {
        $targets = $this->config->slaTargets($priority);
        if (is_array($override)) {
            $response = isset($override['responseMinutes']) ? (int) $override['responseMinutes'] : 0;
            $resolution = isset($override['resolutionMinutes']) ? (int) $override['resolutionMinutes'] : 0;
            if ($response > 0) {
                $targets['responseMinutes'] = $response;
            }
            if ($resolution > 0) {
                $targets['resolutionMinutes'] = $resolution;
            }
        }
        return $targets;
    }

    private function overrideApplied(?array $override): bool
    {
        if (!is_array($override)) {
            return false;
        }
        return (int) ($override['responseMinutes'] ?? 0) > 0 || (int) ($override['resolutionMinutes'] ?? 0) > 0;
    }

    private function policyFor(string $tenantId): SlaPolicyDTO
    {
        if ($this->policies !== null) {
            return $this->policies->forTenant($tenantId);
        }
        return new SlaPolicyDTO(
            id: '',
            tenantId: $tenantId,
            incidentPauseStatuses: ['on_hold'],
            requestResponseMinutes: SlaPolicyService::DEFAULT_REQUEST_RESPONSE,
            requestFulfilmentMinutes: SlaPolicyService::DEFAULT_REQUEST_FULFILMENT,
            changeImplementationMinutes: SlaPolicyService::DEFAULT_CHANGE_IMPLEMENTATION,
            requestPauseStatuses: [],
            changePauseStatuses: [],
            nearBreachPercent: 20,
            createdAt: '',
            updatedAt: '',
        );
    }

    private function addWorking(string $start, int $minutes, ?SlaCalendarDTO $calendar): string
    {
        if ($this->calendars !== null) {
            return $this->calendars->addWorkingMinutes($start, $minutes, $calendar);
        }
        return Dates::addMinutes($start, $minutes);
    }

    /** @return array{calendarId:?string,calendarName:?string,calendarTimezone:string,policySource:string} */
    private function calendarMeta(?SlaCalendarDTO $calendar, string $source): array
    {
        return [
            'calendarId' => $calendar?->id,
            'calendarName' => $calendar?->name,
            'calendarTimezone' => $calendar?->timezone ?? 'UTC',
            'policySource' => $source,
        ];
    }

    private function startPause(SlaDTO $sla, string $status, string $now): void
    {
        if ($sla->pausedAt !== null) {
            return;
        }
        $sla->pausedAt = $now;
        $sla->pauseHistory[] = ['status' => $status, 'pausedAt' => $now, 'resumedAt' => null, 'durationMs' => 0];
    }

    private function endPause(SlaDTO $sla, string $now): int
    {
        if ($sla->pausedAt === null) {
            return 0;
        }
        $pausedFor = max(0, Dates::diffMs($sla->pausedAt, $now));
        $sla->pausedMs += $pausedFor;
        $sla->resolutionDueAt = Dates::addMilliseconds($sla->resolutionDueAt, $pausedFor);
        $sla->pausedAt = null;
        $this->closeOpenPauseHistory($sla, $now, $pausedFor);
        return $pausedFor;
    }

    private function refreshOpenPauseHistory(SlaDTO $sla, string $now, int $elapsed): void
    {
        unset($now);
        for ($i = count($sla->pauseHistory) - 1; $i >= 0; $i--) {
            if (($sla->pauseHistory[$i]['resumedAt'] ?? null) === null) {
                $sla->pauseHistory[$i]['durationMs'] += max(0, $elapsed);
                return;
            }
        }
    }

    private function closeOpenPauseHistory(SlaDTO $sla, string $now, int $pausedFor): void
    {
        for ($i = count($sla->pauseHistory) - 1; $i >= 0; $i--) {
            if (($sla->pauseHistory[$i]['resumedAt'] ?? null) === null) {
                $sla->pauseHistory[$i]['resumedAt'] = $now;
                $sla->pauseHistory[$i]['durationMs'] += max(0, $pausedFor);
                return;
            }
        }
    }

    /** @return array<string, mixed> */
    private function describeInternal(SlaDTO $sla, bool $cancelled, string $now, int $thresholdPercent, bool $resolutionDone = false): array
    {
        $paused = $sla->pausedAt !== null;
        $effectiveResolutionDueAt = $sla->resolutionDueAt;
        if ($paused && $sla->pausedAt !== null) {
            $effectiveResolutionDueAt = Dates::addMilliseconds(
                $sla->resolutionDueAt,
                max(0, Dates::diffMs($sla->pausedAt, $now))
            );
        }

        if ($sla->responseTargetMinutes <= 0) {
            $responseBreached = false;
            $responseState = 'not_applicable';
            $responseRemainingMs = 0;
        } elseif ($sla->firstResponseAt !== null) {
            $responseBreached = Dates::diffMs($sla->responseDueAt, $sla->firstResponseAt) > 0;
            $responseState = $responseBreached ? 'breached' : 'met';
            $responseRemainingMs = Dates::diffMs($sla->firstResponseAt, $sla->responseDueAt);
        } else {
            $responseRemainingMs = Dates::diffMs($now, $sla->responseDueAt);
            $responseBreached = $responseRemainingMs < 0;
            $responseState = $responseBreached ? 'breached' : 'pending';
        }

        if ($sla->resolvedAt !== null || $resolutionDone) {
            $resolvedAt = $sla->resolvedAt ?? $now;
            $resolutionBreached = Dates::diffMs($sla->resolutionDueAt, $resolvedAt) > 0;
            $resolutionState = $resolutionBreached ? 'breached' : 'met';
            $resolutionRemainingMs = Dates::diffMs($resolvedAt, $sla->resolutionDueAt);
        } elseif ($cancelled) {
            $resolutionBreached = false;
            $resolutionState = 'cancelled';
            $resolutionRemainingMs = Dates::diffMs($now, $effectiveResolutionDueAt);
        } else {
            $resolutionRemainingMs = Dates::diffMs($now, $effectiveResolutionDueAt);
            $resolutionBreached = $resolutionRemainingMs < 0;
            $resolutionState = $resolutionBreached ? 'breached' : 'pending';
        }

        $targetMs = max(1, $sla->resolutionTargetMinutes * 60_000);
        $threshold = max(15 * 60_000, (int) round($targetMs * max(1, $thresholdPercent) / 100));
        $atRisk = !$cancelled
            && !$paused
            && $resolutionState === 'pending'
            && $resolutionRemainingMs >= 0
            && $resolutionRemainingMs <= $threshold;
        $responseAtRisk = !$cancelled
            && $sla->responseTargetMinutes > 0
            && $responseState === 'pending'
            && $responseRemainingMs >= 0
            && $responseRemainingMs <= max(15 * 60_000, (int) round($sla->responseTargetMinutes * 60_000 * max(1, $thresholdPercent) / 100));

        return [
            'responseTargetMinutes' => $sla->responseTargetMinutes,
            'resolutionTargetMinutes' => $sla->resolutionTargetMinutes,
            'responseDueAt' => $sla->responseDueAt,
            'resolutionDueAt' => $effectiveResolutionDueAt,
            'firstResponseAt' => $sla->firstResponseAt,
            'resolvedAt' => $sla->resolvedAt,
            'pausedAt' => $sla->pausedAt,
            'pausedMs' => $sla->pausedMs + ($paused && $sla->pausedAt !== null ? max(0, Dates::diffMs($sla->pausedAt, $now)) : 0),
            'paused' => $paused,
            'responseState' => $responseState,
            'resolutionState' => $resolutionState,
            'responseBreached' => $responseBreached && !$cancelled,
            'resolutionBreached' => $resolutionBreached && !$cancelled,
            'breached' => !$cancelled && ($responseBreached || $resolutionBreached),
            'responseRemainingMs' => $responseRemainingMs,
            'resolutionRemainingMs' => $resolutionRemainingMs,
            'atRisk' => $atRisk,
            'responseAtRisk' => $responseAtRisk,
            'resolutionAtRisk' => $atRisk,
            'nearBreach' => $atRisk || $responseAtRisk,
            'calendarId' => $sla->calendarId,
            'calendarName' => $sla->calendarName,
            'calendarTimezone' => $sla->calendarTimezone,
            'policySource' => $sla->policySource,
            'pauseHistory' => array_values($sla->pauseHistory),
        ];
    }
}
