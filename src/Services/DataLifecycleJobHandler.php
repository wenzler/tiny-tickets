<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\JobHandlerInterface;
use TinyTickets\Dto\JobDTO;

/** Durable worker consumer for Governance records/data lifecycle sweeps. */
final class DataLifecycleJobHandler implements JobHandlerInterface
{
    public function __construct(private readonly DataLifecycleService $lifecycle)
    {
    }

    public function type(): string
    {
        return 'data_lifecycle';
    }

    public function handle(JobDTO $job): array
    {
        $payload = is_array($job->payload) ? $job->payload : [];
        $input = [];
        if (array_key_exists('dryRun', $payload)) {
            $input['dryRun'] = filter_var($payload['dryRun'], FILTER_VALIDATE_BOOLEAN);
        }
        if (isset($payload['objectTypes']) && is_array($payload['objectTypes'])) {
            $input['objectTypes'] = array_values(array_map('strval', $payload['objectTypes']));
        }
        $tenantIds = $job->tenantId !== null && $job->tenantId !== '' ? [$job->tenantId] : $this->lifecycle->tenantIds();
        $summaries = [];
        foreach ($tenantIds as $tenantId) {
            try {
                $summary = $this->lifecycle->runSystem($tenantId, $input);
                $summaries[$tenantId] = [
                    'moved' => $summary['moved'] ?? [],
                    'errors' => $summary['errors'] ?? [],
                    'archivedYears' => $summary['archivedYears'] ?? [],
                ];
            } catch (\Throwable $e) {
                $summaries[$tenantId] = ['errors' => [$e->getMessage()], 'moved' => []];
            }
        }
        return [
            'dryRun' => (bool) ($input['dryRun'] ?? false),
            'tenants' => $summaries,
        ];
    }
}
