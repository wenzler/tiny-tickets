<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Service level clock for an incident. Response and resolution targets are
 * snapshotted from the priority policy at creation time. `pausedMs` accumulates
 * completed On hold periods; while On hold, `pausedAt` is set and time is added
 * to the resolution due date when the incident resumes.
 */
final class SlaDTO
{
    public function __construct(
        public int $responseTargetMinutes = 0,
        public int $resolutionTargetMinutes = 0,
        public string $responseDueAt = '',
        public string $resolutionDueAt = '',
        public ?string $firstResponseAt = null,
        public ?string $resolvedAt = null,
        public ?string $pausedAt = null,
        public int $pausedMs = 0,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['responseTargetMinutes'] ?? 0),
            (int) ($data['resolutionTargetMinutes'] ?? 0),
            (string) ($data['responseDueAt'] ?? ''),
            (string) ($data['resolutionDueAt'] ?? ''),
            isset($data['firstResponseAt']) ? (string) $data['firstResponseAt'] : null,
            isset($data['resolvedAt']) ? (string) $data['resolvedAt'] : null,
            isset($data['pausedAt']) ? (string) $data['pausedAt'] : null,
            (int) ($data['pausedMs'] ?? 0),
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
        ];
    }
}
