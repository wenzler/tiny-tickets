<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\JobHandlerInterface;
use TinyTickets\Dto\JobDTO;

/** Durable job handler that performs one signed outbound webhook attempt. */
final class WebhookDeliveryJobHandler implements JobHandlerInterface
{
    public function __construct(private readonly WebhookService $webhooks)
    {
    }

    public function type(): string
    {
        return WebhookService::JOB_TYPE;
    }

    public function handle(JobDTO $job): array
    {
        return $this->webhooks->deliverJob($job);
    }
}
