<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Evidence;

use TinyTickets\Contracts\GovernanceEvidenceProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\GovernanceComplianceService;

/** Indexes Governance assessment evidence snapshots and approved manifests. */
final class ComplianceEvidenceProvider implements GovernanceEvidenceProviderInterface
{
    public function __construct(private readonly GovernanceComplianceService $compliance)
    {
    }

    public function id(): string
    {
        return 'assessment_evidence';
    }

    public function label(): string
    {
        return 'Assessment evidence snapshots';
    }

    public function app(): string
    {
        return 'governance';
    }

    public function category(): string
    {
        return 'compliance';
    }

    public function evidence(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $out = [];
        foreach ($this->compliance->allAssessments($tenantId) as $assessment) {
            if (!is_array($assessment)) {
                continue;
            }
            $evidence = is_array($assessment['evidence'] ?? null) ? $assessment['evidence'] : [];
            $nodeId = (string) ($evidence['nodeId'] ?? '');
            $revisionId = (string) ($evidence['revisionId'] ?? '');
            $manifestId = (string) ($evidence['manifestId'] ?? '');
            if ($nodeId === '' && $revisionId === '' && $manifestId === '') {
                continue;
            }
            $verified = !empty($evidence['verified']) && $manifestId !== '';
            $status = $manifestId !== ''
                ? ($verified ? 'verified' : 'pending_verification')
                : ($revisionId !== '' ? 'snapshot' : 'pending');
            $drawerLink = (string) ($evidence['drawerLink'] ?? '');
            $subject = is_array($assessment['subject'] ?? null) ? $assessment['subject'] : [];
            $reference = (string) ($assessment['reference'] ?? $assessment['id']);
            $title = (string) ($assessment['title'] ?? 'Governance assessment');
            $at = (string) ($assessment['approvedAt'] ?? $assessment['submittedAt'] ?? $assessment['updatedAt'] ?? $assessment['createdAt'] ?? '');
            $out[] = [
                'id' => (string) ($assessment['id'] ?? $reference),
                'evidenceType' => $manifestId !== '' ? 'manifest' : 'snapshot',
                'reference' => $reference,
                'title' => $title,
                'status' => $status,
                'verified' => $verified,
                'targetType' => 'assessment',
                'targetId' => (string) ($assessment['id'] ?? ''),
                'targetLabel' => $reference . ' · ' . $title,
                'app' => 'governance',
                'manifestId' => $manifestId !== '' ? $manifestId : null,
                'hash' => (string) ($evidence['manifestHash'] ?? $evidence['revisionHash'] ?? ''),
                'at' => $at,
                'expiresAt' => null,
                'link' => $drawerLink !== '' ? '#' . $drawerLink : '#/governance/compliance',
                'details' => [
                    'frameworkId' => (string) ($assessment['frameworkId'] ?? ''),
                    'frameworkLabel' => (string) ($assessment['frameworkLabel'] ?? ''),
                    'templateId' => (string) ($assessment['templateId'] ?? ''),
                    'templateTitle' => (string) ($assessment['templateTitle'] ?? ''),
                    'templateVersion' => (int) ($assessment['templateVersion'] ?? 1),
                    'subjectType' => (string) ($subject['type'] ?? ''),
                    'subjectId' => (string) ($subject['id'] ?? ''),
                    'subjectName' => (string) ($subject['name'] ?? ''),
                    'serviceId' => in_array((string) ($subject['type'] ?? ''), ['service', 'asset'], true) ? (string) ($subject['id'] ?? '') : null,
                    'serviceName' => in_array((string) ($subject['type'] ?? ''), ['service', 'asset'], true) ? (string) ($subject['name'] ?? '') : null,
                    'nodeId' => $nodeId !== '' ? $nodeId : null,
                    'revisionId' => $revisionId !== '' ? $revisionId : null,
                    'riskScore' => $assessment['riskScore'] ?? null,
                    'assessmentStatus' => (string) ($assessment['status'] ?? ''),
                ],
            ];
        }
        return $out;
    }
}
