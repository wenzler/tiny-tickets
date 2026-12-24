<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\JobHandlerInterface;
use TinyTickets\Dto\JobDTO;

/** Durable job handler that renders a scheduled KPI report and queues outbox email. */
final class ReportDeliveryJobHandler implements JobHandlerInterface
{
    public function __construct(private readonly ReportSubscriptionService $reports)
    {
    }

    public function type(): string
    {
        return ReportSubscriptionService::JOB_TYPE;
    }

    public function handle(JobDTO $job): array
    {
        return $this->reports->deliverJob($job);
    }
}
