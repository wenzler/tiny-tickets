<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\SlaDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\ItsmConfig;

/**
 * Service level clock calculations.
 *
 * Policy (documented in README):
 *  - Response and resolution targets are snapshotted from the priority policy.
 *  - The first public agent reply (or resolving the incident) stops the
 *    response clock.
 *  - On hold pauses only the resolution clock. When the incident leaves hold,
 *    the paused duration is added to the resolution due date.
 *  - Reopening extends the resolution due date by the time spent Resolved or
 *    Closed, so time spent waiting for the requester does not count against SLA.
 *  - A priority change recalculates both due dates from the creation time,
 *    preserving paused time.
 *  - Cancelled incidents never count as SLA breaches.
 */
final class SlaService
{
    public function __construct(private readonly ItsmConfig $config)
    {
    }

    /**
     * @param array{responseMinutes?:?int,resolutionMinutes?:?int}|null $override contract entitlement override
     */
    public function initial(string $priority, string $now, ?array $override = null): SlaDTO
    {
        $targets = $this->targets($priority, $override);
        return new SlaDTO(
            responseTargetMinutes: $targets['responseMinutes'],
            resolutionTargetMinutes: $targets['resolutionMinutes'],
            responseDueAt: Dates::addMinutes($now, $targets['responseMinutes']),
            resolutionDueAt: Dates::addMinutes($now, $targets['resolutionMinutes']),
        );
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

    /** Stop the response clock at the first public agent reply. */
    public function recordFirstResponse(TicketDTO $ticket, string $now): bool
    {
        if ($ticket->sla->firstResponseAt !== null) {
            return false;
        }
        $ticket->sla->firstResponseAt = $now;
        return true;
    }

    /** Recalculate SLA targets after impact, urgency or the major flag changes priority. */
    /**
     * @param array{responseMinutes?:?int,resolutionMinutes?:?int}|null $override
     */
    public function onPriorityChanged(TicketDTO $ticket, string $newPriority, string $now, ?array $override = null): void
    {
        $targets = $this->targets($newPriority, $override);
        $sla = $ticket->sla;
        $sla->responseTargetMinutes = $targets['responseMinutes'];
        $sla->resolutionTargetMinutes = $targets['resolutionMinutes'];

        if ($sla->firstResponseAt === null) {
            $sla->responseDueAt = Dates::addMinutes($ticket->createdAt, $targets['responseMinutes']);
        }

        $baseDue = Dates::addMinutes($ticket->createdAt, $targets['resolutionMinutes']);
        if ($sla->pausedAt !== null) {
            // Fold the pause time elapsed so far into the stored due date and
            // accumulated pause counter, then restart the pause window at
            // "now". Without this, the current pause would be counted twice
            // (once here and again when the incident resumes).
            $sla->pausedMs += max(0, Dates::diffMs($sla->pausedAt, $now));
            $sla->resolutionDueAt = Dates::addMilliseconds($baseDue, $sla->pausedMs);
            $sla->pausedAt = $now;
        } else {
            $sla->resolutionDueAt = Dates::addMilliseconds($baseDue, $sla->pausedMs);
        }
    }

    /**
     * Apply SLA side effects for a workflow transition. Call after
     * `$ticket->status` has been updated to `$to`.
     */
    public function onTransition(TicketDTO $ticket, string $from, string $to, string $now): void
    {
        $sla = $ticket->sla;

        if ($to === 'on_hold' && $from !== 'on_hold') {
            if ($sla->pausedAt === null) {
                $sla->pausedAt = $now;
            }
            return;
        }

        if ($from === 'on_hold' && $to !== 'on_hold') {
            $this->endPause($sla, $now);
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
        if (in_array($from, ['resolved', 'closed'], true) && $to === 'in_progress') {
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
     * Presentation-ready SLA state for API responses.
     *
     * @return array<string, mixed>
     */
    public function describe(SlaDTO $sla, TicketDTO $ticket, ?string $now = null): array
    {
        $now ??= Dates::now();
        $paused = $sla->pausedAt !== null;

        $effectiveResolutionDueAt = $sla->resolutionDueAt;
        if ($paused && $sla->pausedAt !== null) {
            $effectiveResolutionDueAt = Dates::addMilliseconds(
                $sla->resolutionDueAt,
                max(0, Dates::diffMs($sla->pausedAt, $now))
            );
        }

        // Response clock.
        if ($sla->firstResponseAt !== null) {
            $responseBreached = Dates::diffMs($sla->responseDueAt, $sla->firstResponseAt) > 0;
            $responseState = $responseBreached ? 'breached' : 'met';
            $responseRemainingMs = Dates::diffMs($sla->firstResponseAt, $sla->responseDueAt);
        } else {
            $responseRemainingMs = Dates::diffMs($now, $sla->responseDueAt);
            $responseBreached = $responseRemainingMs < 0;
            $responseState = $responseBreached ? 'breached' : 'pending';
        }

        // Resolution clock.
        if ($sla->resolvedAt !== null) {
            $resolutionBreached = Dates::diffMs($sla->resolutionDueAt, $sla->resolvedAt) > 0;
            $resolutionState = $resolutionBreached ? 'breached' : 'met';
            $resolutionRemainingMs = Dates::diffMs($sla->resolvedAt, $sla->resolutionDueAt);
        } elseif ($ticket->status === 'cancelled') {
            $resolutionBreached = false;
            $resolutionState = 'cancelled';
            $resolutionRemainingMs = Dates::diffMs($now, $effectiveResolutionDueAt);
        } else {
            $resolutionRemainingMs = Dates::diffMs($now, $effectiveResolutionDueAt);
            $resolutionBreached = $resolutionRemainingMs < 0;
            $resolutionState = $resolutionBreached ? 'breached' : 'pending';
        }

        $cancelled = $ticket->status === 'cancelled';
        $targetMs = max(1, $sla->resolutionTargetMinutes * 60_000);
        $threshold = max(15 * 60_000, (int) round($targetMs * 0.2));
        $atRisk = !$cancelled
            && !$paused
            && $resolutionState === 'pending'
            && $resolutionRemainingMs >= 0
            && $resolutionRemainingMs <= $threshold;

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
        ];
    }

    /** True when the incident has missed either SLA, ignoring Cancelled tickets. */
    public function isBreached(TicketDTO $ticket, ?string $now = null): bool
    {
        return (bool) $this->describe($ticket->sla, $ticket, $now)['breached'];
    }

    private function endPause(SlaDTO $sla, string $now): void
    {
        if ($sla->pausedAt === null) {
            return;
        }
        $pausedFor = max(0, Dates::diffMs($sla->pausedAt, $now));
        $sla->pausedMs += $pausedFor;
        $sla->resolutionDueAt = Dates::addMilliseconds($sla->resolutionDueAt, $pausedFor);
        $sla->pausedAt = null;
    }
}
