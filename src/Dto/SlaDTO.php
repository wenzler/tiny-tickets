<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Service level clock state. Response and resolution/fulfilment/implementation
 * targets are snapshotted from the effective policy at creation time.
 * `pausedMs` accumulates completed pause periods; while paused, `pausedAt` is
 * set and time is added to the resolution due date when work resumes.
 * `pauseHistory` records each pause interval for audit/history display and
 * `calendarId`/`calendarName`/`policySource` show the effective SLA basis.
 */
final class SlaDTO
{
    /**
     * @param array<int, array{status:string,pausedAt:string,resumedAt:?string,durationMs:int}> $pauseHistory
     */
    public function __construct(
        public int $responseTargetMinutes = 0,
        public int $resolutionTargetMinutes = 0,
        public string $responseDueAt = '',
        public string $resolutionDueAt = '',
        public ?string $firstResponseAt = null,
        public ?string $resolvedAt = null,
        public ?string $pausedAt = null,
        public int $pausedMs = 0,
        public ?string $calendarId = null,
        public ?string $calendarName = null,
        public string $calendarTimezone = 'UTC',
        public string $policySource = 'priority_sla',
        public array $pauseHistory = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        $history = [];
        foreach (($data['pauseHistory'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $history[] = [
                'status' => (string) ($entry['status'] ?? 'paused'),
                'pausedAt' => (string) ($entry['pausedAt'] ?? ''),
                'resumedAt' => isset($entry['resumedAt']) && $entry['resumedAt'] !== '' ? (string) $entry['resumedAt'] : null,
                'durationMs' => (int) ($entry['durationMs'] ?? 0),
            ];
        }
        return new self(
            (int) ($data['responseTargetMinutes'] ?? 0),
            (int) ($data['resolutionTargetMinutes'] ?? 0),
            (string) ($data['responseDueAt'] ?? ''),
            (string) ($data['resolutionDueAt'] ?? ''),
            isset($data['firstResponseAt']) && $data['firstResponseAt'] !== '' ? (string) $data['firstResponseAt'] : null,
            isset($data['resolvedAt']) && $data['resolvedAt'] !== '' ? (string) $data['resolvedAt'] : null,
            isset($data['pausedAt']) && $data['pausedAt'] !== '' ? (string) $data['pausedAt'] : null,
            (int) ($data['pausedMs'] ?? 0),
            isset($data['calendarId']) && $data['calendarId'] !== '' ? (string) $data['calendarId'] : null,
            isset($data['calendarName']) && $data['calendarName'] !== '' ? (string) $data['calendarName'] : null,
            (string) ($data['calendarTimezone'] ?? 'UTC') ?: 'UTC',
            (string) ($data['policySource'] ?? 'priority_sla') ?: 'priority_sla',
            $history,
        );
    }

    public function toArray(): array
    {
        return [
            'responseTargetMinutes' => $this->responseTargetMinutes,
            'resolutionTargetMinutes' => $this->resolutionTargetMinutes,
            'responseDueAt' => $this->responseDueAt,
            'resolutionDueAt' => $this->resolutionDueAt,
            'firstResponseAt' => $this->firstResponseAt,
            'resolvedAt' => $this->resolvedAt,
            'pausedAt' => $this->pausedAt,
            'pausedMs' => $this->pausedMs,
            'calendarId' => $this->calendarId,
            'calendarName' => $this->calendarName,
            'calendarTimezone' => $this->calendarTimezone,
            'policySource' => $this->policySource,
            'pauseHistory' => array_values($this->pauseHistory),
        ];
    }
}
