<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\JobHandlerInterface;
use TinyTickets\Dto\JobDTO;

/** Durable worker consumer creating scheduled Governance assessment cycles. */
final class GovernanceAssessmentJobHandler implements JobHandlerInterface
{
    public function __construct(private readonly GovernanceComplianceService $compliance)
    {
    }

    public function type(): string
    {
        return 'governance_assessments';
    }

    public function handle(JobDTO $job): array
    {
        $payload = is_array($job->payload) ? $job->payload : [];
        $now = isset($payload['now']) && is_string($payload['now']) && trim($payload['now']) !== '' ? trim($payload['now']) : null;
        $tenantIds = $job->tenantId !== null && $job->tenantId !== '' ? [$job->tenantId] : $this->compliance->tenantIds();
        $summaries = [];
        foreach ($tenantIds as $tenantId) {
            try {
                $summary = $this->compliance->runSchedulesSystem($tenantId, $now);
                $summaries[$tenantId] = [
                    'created' => $summary['created'] ?? [],
                    'createdCount' => $summary['createdCount'] ?? 0,
                    'reminders' => $summary['reminders'] ?? 0,
                    'escalations' => $summary['escalations'] ?? 0,
                    'errors' => [],
                ];
            } catch (\Throwable $e) {
                $summaries[$tenantId] = ['created' => [], 'createdCount' => 0, 'reminders' => 0, 'escalations' => 0, 'errors' => [$e->getMessage()]];
            }
        }
        return [
            'runAt' => $now,
            'tenants' => $summaries,
        ];
    }
}
