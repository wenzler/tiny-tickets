<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Audit;

use TinyTickets\Contracts\GovernanceAuditSourceInterface;
use TinyTickets\Services\GovernanceComplianceService;

/** Normalises the Governance compliance audit trail for the unified audit view. */
final class ComplianceAuditSource implements GovernanceAuditSourceInterface
{
    public function __construct(private readonly GovernanceComplianceService $compliance)
    {
    }

    public function id(): string
    {
        return 'compliance';
    }

    public function label(): string
    {
        return 'Governance compliance audit';
    }

    public function category(): string
    {
        return 'compliance';
    }

    public function app(): string
    {
        return 'governance';
    }

    public function events(string $tenantId): array
    {
        $out = [];
        foreach ($this->compliance->auditLogRows($tenantId) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawAction = (string) ($row['action'] ?? 'event');
            $entityType = (string) ($row['entityType'] ?? '');
            $entityId = (string) ($row['entityId'] ?? '');
            $details = is_array($row['details'] ?? null) ? $row['details'] : [];
            $targetLabel = (string) ($details['reference'] ?? $details['title'] ?? $details['name'] ?? $entityId);
            $summary = 'Governance ' . $entityType . ' ' . str_replace('_', ' ', $rawAction);
            if ($targetLabel !== '') {
                $summary .= ': ' . $targetLabel;
            }
            $outcome = 'info';
            if (preg_match('/(rejected|deleted|failed|blocked|reset|self_approval)/', $rawAction) === 1) {
                $outcome = 'warning';
            } elseif (preg_match('/(approved|verified|acknowledged|submitted|created|completed|signed)/', $rawAction) === 1) {
                $outcome = 'success';
            }
            $out[] = [
                'id' => (string) ($row['id'] ?? ''),
                'at' => (string) ($row['at'] ?? ''),
                'action' => 'compliance.' . $rawAction,
                'outcome' => $outcome,
                'actorId' => isset($row['actorId']) && is_string($row['actorId']) ? $row['actorId'] : null,
                'actorName' => (string) ($row['actorName'] ?? ''),
                'targetType' => $entityType,
                'targetId' => $entityId !== '' ? $entityId : null,
                'targetLabel' => $targetLabel,
                'summary' => trim($summary),
                'details' => array_merge($details, ['entityType' => $entityType, 'entityId' => $entityId]),
            ];
        }
        return $out;
    }
}
