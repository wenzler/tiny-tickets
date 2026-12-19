<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\JobHandlerInterface;
use TinyTickets\Dto\JobDTO;

/** Core durable job consumer wrapping idempotent SLA alert checks. */
final class SlaCheckJobHandler implements JobHandlerInterface
{
    public function __construct(private readonly SlaAlertService $slaAlerts)
    {
    }

    public function type(): string
    {
        return 'sla_check';
    }

    public function handle(JobDTO $job): array
    {
        $dryRun = filter_var($job->payload['dryRun'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($job->tenantId !== null && $job->tenantId !== '') {
            $summary = $this->slaAlerts->checkTenant($job->tenantId, $dryRun);
            return [
                'dryRun' => $dryRun,
                'tenants' => [[
                    'tenantId' => $summary['tenantId'],
                    'checked' => $summary['checked'],
                    'created' => $summary['created'],
                    'skipped' => $summary['skipped'],
                    'alerts' => count($summary['alerts']),
                ]],
            ];
        }
        $tenants = [];
        foreach ($this->slaAlerts->checkAll($dryRun) as $slug => $summary) {
            $tenants[] = [
                'tenantSlug' => (string) $slug,
                'tenantId' => $summary['tenantId'],
                'checked' => $summary['checked'],
                'created' => $summary['created'],
                'skipped' => $summary['skipped'],
                'alerts' => count($summary['alerts']),
            ];
        }
        return ['dryRun' => $dryRun, 'tenants' => $tenants];
    }
}
