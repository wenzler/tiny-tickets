<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\JobHandlerInterface;
use TinyTickets\Dto\JobDTO;

/** Durable worker consumer advancing/resuming Skywriter plans after restart or timeout. */
final class SkywriterPlanJobHandler implements JobHandlerInterface
{
    public function __construct(private readonly SkywriterPlanService $plans)
    {
    }

    public function type(): string
    {
        return SkywriterPlanService::JOB_TYPE;
    }

    public function handle(JobDTO $job): array
    {
        $tenantId = $job->tenantId !== null ? trim($job->tenantId) : '';
        $payload = is_array($job->payload) ? $job->payload : [];
        $planId = isset($payload['planId']) && is_scalar($payload['planId']) ? trim((string) $payload['planId']) : '';
        if ($tenantId === '' || $planId === '') {
            throw new \InvalidArgumentException('skywriter_plan_advance jobs require a tenantId and payload.planId.');
        }
        return $this->plans->advanceFromJob($tenantId, $planId);
    }
}
