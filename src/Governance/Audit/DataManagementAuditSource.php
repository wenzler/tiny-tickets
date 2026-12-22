<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Audit;

use TinyTickets\Contracts\GovernanceAuditSourceInterface;
use TinyTickets\Services\DataAuditService;

/** Normalises the data-management maker-checker log for the unified audit view. */
final class DataManagementAuditSource implements GovernanceAuditSourceInterface
{
    public function __construct(private readonly DataAuditService $dataAudit)
    {
    }

    public function id(): string
    {
        return 'data_management';
    }

    public function label(): string
    {
        return 'Data management log';
    }

    public function category(): string
    {
        return 'data_governance';
    }

    public function app(): string
    {
        return 'tiny_tickets';
    }

    public function events(string $tenantId): array
    {
        $labels = [
            'submitted' => 'Data-management change submitted',
            'approved' => 'Data-management change approved',
            'rejected' => 'Data-management change rejected',
            'direct' => 'Direct data-management change',
        ];
        $out = [];
        foreach ($this->dataAudit->rowsForTenant($tenantId) as $row) {
            $event = (string) ($row['event'] ?? 'direct');
            $path = (string) ($row['path'] ?? '');
            $targetId = (string) ($row['changeId'] ?? $row['targetId'] ?? $row['id'] ?? '');
            $targetLabel = (string) ($row['targetLabel'] ?? $path);
            $summary = (string) ($row['summary'] ?? '');
            if ($summary === '') {
                $summary = ($labels[$event] ?? ucfirst(str_replace('_', ' ', $event))) . ' · ' . strtoupper((string) ($row['method'] ?? 'PATCH')) . ' ' . $path;
            }
            $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
            $out[] = [
                'id' => (string) ($row['id'] ?? ''),
                'at' => (string) ($row['at'] ?? ''),
                'action' => 'data_management.' . $event,
                'outcome' => $event === 'approved' ? 'success' : ($event === 'rejected' ? 'warning' : 'info'),
                'actorId' => isset($row['actorId']) && is_string($row['actorId']) ? $row['actorId'] : null,
                'actorName' => (string) ($row['actorName'] ?? ''),
                'targetType' => 'data_management',
                'targetId' => $targetId !== '' ? $targetId : null,
                'targetLabel' => $targetLabel,
                'summary' => $summary,
                'details' => [
                    'area' => (string) ($row['area'] ?? ''),
                    'scope' => (string) ($row['scope'] ?? ''),
                    'method' => (string) ($row['method'] ?? ''),
                    'path' => $path,
                    'action' => (string) ($row['action'] ?? ''),
                    'changeId' => $row['changeId'] ?? null,
                    'decisionNote' => $row['decisionNote'] ?? null,
                    'payloadKeys' => array_keys($payload),
                ],
            ];
        }
        return $out;
    }
}
