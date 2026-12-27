<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\JobHandlerInterface;
use TinyTickets\Dto\JobDTO;

/** Durable worker consumer for bounded Skywriter alert/health scans. */
final class SkywriterObservabilityJobHandler implements JobHandlerInterface
{
    public function __construct(private readonly SkywriterObservabilityService $observability)
    {
    }

    public function type(): string
    {
        return SkywriterObservabilityService::JOB_TYPE;
    }

    public function handle(JobDTO $job): array
    {
        $tenantId = $job->tenantId !== null ? trim($job->tenantId) : '';
        if ($tenantId === '') {
            throw new \InvalidArgumentException('skywriter_health_scan jobs require a tenantId.');
        }
        return $this->observability->evaluateFromJob($tenantId, is_array($job->payload) ? $job->payload : []);
    }
}
