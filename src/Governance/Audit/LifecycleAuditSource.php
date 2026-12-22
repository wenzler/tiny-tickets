<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Audit;

use TinyTickets\Contracts\GovernanceAuditSourceInterface;
use TinyTickets\Services\DataLifecycleService;

/** Normalises the Governance data-lifecycle ledger for the unified audit view. */
final class LifecycleAuditSource implements GovernanceAuditSourceInterface
{
    public function __construct(private readonly DataLifecycleService $lifecycle)
    {
    }

    public function id(): string
    {
        return 'lifecycle';
    }

    public function label(): string
    {
        return 'Data lifecycle ledger';
    }

    public function category(): string
    {
        return 'retention';
    }

    public function app(): string
    {
        return 'governance';
    }

    public function events(string $tenantId): array
    {
        $labels = [
            'policy_updated' => 'Lifecycle policy updated',
            'archive' => 'Archived eligible records',
            'stage2' => 'Moved archive package to stage-2 cold storage',
            'expire' => 'Expired archive package',
            'restore' => 'Restored archived records',
            'hold_created' => 'Legal/retention hold created',
            'hold_released' => 'Legal/retention hold released',
            'anonymize' => 'Anonymised archive package',
            'review_required' => 'Governance review required',
            'review_resolved' => 'Governance review resolved',
            'approval_requested' => 'Four-eyes lifecycle approval requested',
            'approval_approved' => 'Lifecycle approval approved',
            'approval_rejected' => 'Lifecycle approval rejected',
            'preview' => 'Lifecycle archive previewed',
        ];
        $warnings = ['expire', 'hold_created', 'review_required', 'approval_rejected'];
        $successes = ['archive', 'stage2', 'restore', 'anonymize', 'hold_released', 'review_resolved', 'approval_approved'];
        $out = [];
        foreach ($this->lifecycle->ledger($tenantId) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawAction = (string) ($row['action'] ?? 'event');
            $action = 'lifecycle.' . $rawAction;
            $objectType = (string) ($row['objectType'] ?? '');
            $details = is_array($row['details'] ?? null) ? $row['details'] : [];
            $targetType = match ($rawAction) {
                'policy_updated' => 'lifecycle_policy',
                'hold_created', 'hold_released' => 'archive_hold',
                'approval_requested', 'approval_approved', 'approval_rejected' => 'archive_approval',
                'review_required', 'review_resolved' => 'archive_review',
                default => 'archive_entry',
            };
            $targetId = (string) ($details['entryId'] ?? $details['holdId'] ?? $details['approvalId'] ?? $details['reviewId'] ?? $details['objectId'] ?? '');
            $targetLabel = trim((string) ($details['label'] ?? $details['title'] ?? $details['reference'] ?? $objectType));
            $summary = $labels[$rawAction] ?? ucfirst(str_replace('_', ' ', $rawAction));
            if ($targetLabel !== '' && $targetLabel !== $objectType) {
                $summary .= ': ' . $targetLabel;
            } elseif ($objectType !== '') {
                $summary .= ' (' . str_replace('_', ' ', $objectType) . ')';
            }
            $out[] = [
                'id' => (string) ($row['id'] ?? ''),
                'at' => (string) ($row['at'] ?? ''),
                'action' => $action,
                'outcome' => in_array($rawAction, $warnings, true) ? 'warning' : (in_array($rawAction, $successes, true) ? 'success' : 'info'),
                'actorId' => isset($row['actorId']) && is_string($row['actorId']) ? $row['actorId'] : null,
                'actorName' => (string) ($row['actorName'] ?? ''),
                'targetType' => $targetType,
                'targetId' => $targetId !== '' ? $targetId : null,
                'targetLabel' => $targetLabel !== '' ? $targetLabel : $objectType,
                'summary' => $summary,
                'details' => array_merge($details, ['objectType' => $objectType]),
            ];
        }
        return $out;
    }
}
