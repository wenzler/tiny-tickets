<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Tenant-scoped scheduled KPI report subscription. Reports are rendered by a
 * durable job and queued into the mail outbox; no secrets are stored.
 */
final class ReportSubscriptionDTO
{
    public const SCHEDULES = ['daily', 'weekly', 'monthly'];

    /**
     * @param string[] $recipients
     * @param array<string,string|null> $filters
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $report,
        public string $format,
        public array $recipients,
        public string $schedule,
        public ?int $dayOfWeek,
        public ?int $dayOfMonth,
        public int $hourUtc,
        public int $minuteUtc,
        public string $timezone,
        public int $windowDays,
        public array $filters,
        public bool $enabled,
        public string $createdById,
        public string $createdAt,
        public string $updatedAt,
        public ?string $lastRunAt = null,
        public ?string $lastRunStatus = null,
        public ?string $lastError = null,
        public ?string $lastPeriodKey = null,
        public ?string $lastRunId = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $recipients = [];
        foreach (($data['recipients'] ?? []) as $email) {
            if (is_string($email) && $email !== '') {
                $recipients[] = strtolower(trim($email));
            }
        }
        $filters = [];
        foreach (($data['filters'] ?? []) as $key => $value) {
            if (is_string($key) && is_string($value) && trim($value) !== '') {
                $filters[$key] = trim($value);
            }
        }
        return new self(
            id: (string) ($data['id'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            report: (string) ($data['report'] ?? 'kpis'),
            format: (string) ($data['format'] ?? 'csv'),
            recipients: array_values(array_unique($recipients)),
            schedule: (string) ($data['schedule'] ?? 'weekly'),
            dayOfWeek: isset($data['dayOfWeek']) && $data['dayOfWeek'] !== null ? (int) $data['dayOfWeek'] : null,
            dayOfMonth: isset($data['dayOfMonth']) && $data['dayOfMonth'] !== null ? (int) $data['dayOfMonth'] : null,
            hourUtc: max(0, min(23, (int) ($data['hourUtc'] ?? 7))),
            minuteUtc: max(0, min(59, (int) ($data['minuteUtc'] ?? 0))),
            timezone: (string) ($data['timezone'] ?? 'UTC'),
            windowDays: max(1, min(3660, (int) ($data['windowDays'] ?? 30))),
            filters: $filters,
            enabled: (bool) ($data['enabled'] ?? true),
            createdById: (string) ($data['createdById'] ?? ''),
            createdAt: (string) ($data['createdAt'] ?? ''),
            updatedAt: (string) ($data['updatedAt'] ?? ''),
            lastRunAt: isset($data['lastRunAt']) && $data['lastRunAt'] !== '' ? (string) $data['lastRunAt'] : null,
            lastRunStatus: isset($data['lastRunStatus']) && $data['lastRunStatus'] !== '' ? (string) $data['lastRunStatus'] : null,
            lastError: isset($data['lastError']) && $data['lastError'] !== '' ? (string) $data['lastError'] : null,
            lastPeriodKey: isset($data['lastPeriodKey']) && $data['lastPeriodKey'] !== '' ? (string) $data['lastPeriodKey'] : null,
            lastRunId: isset($data['lastRunId']) && $data['lastRunId'] !== '' ? (string) $data['lastRunId'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'report' => $this->report,
            'format' => $this->format,
            'recipients' => $this->recipients,
            'schedule' => $this->schedule,
            'dayOfWeek' => $this->dayOfWeek,
            'dayOfMonth' => $this->dayOfMonth,
            'hourUtc' => $this->hourUtc,
            'minuteUtc' => $this->minuteUtc,
            'timezone' => $this->timezone,
            'windowDays' => $this->windowDays,
            'filters' => $this->filters,
            'enabled' => $this->enabled,
            'createdById' => $this->createdById,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'lastRunAt' => $this->lastRunAt,
            'lastRunStatus' => $this->lastRunStatus,
            'lastError' => $this->lastError,
            'lastPeriodKey' => $this->lastPeriodKey,
            'lastRunId' => $this->lastRunId,
        ];
    }

    public function toPublic(): array
    {
        return $this->toArray();
    }
}
