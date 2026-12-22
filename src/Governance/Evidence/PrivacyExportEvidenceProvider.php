<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Evidence;

use TinyTickets\Contracts\GovernanceEvidenceProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\PrivacyRequestService;
use TinyTickets\Support\Dates;

/** Indexes privacy subject export artifacts (metadata only, never bundle contents). */
final class PrivacyExportEvidenceProvider implements GovernanceEvidenceProviderInterface
{
    public function __construct(private readonly PrivacyRequestService $privacyRequests)
    {
    }

    public function id(): string
    {
        return 'privacy_exports';
    }

    public function label(): string
    {
        return 'Privacy subject exports';
    }

    public function app(): string
    {
        return 'governance';
    }

    public function category(): string
    {
        return 'privacy';
    }

    public function evidence(AuthContextDTO $ctx): array
    {
        $now = Dates::now();
        $out = [];
        foreach ($this->privacyRequests->exportArtifactsForTenant($ctx->tenant->id) as $export) {
            $expiresAt = $export['expiresAt'] ?? null;
            $releasedAt = $export['releasedAt'] ?? null;
            $expired = is_string($expiresAt) && $expiresAt !== '' && Dates::isPast($expiresAt, $now);
            $status = $expired ? 'expired' : ($releasedAt !== null && $releasedAt !== '' ? 'released' : 'prepared');
            $out[] = [
                'id' => (string) ($export['id'] ?? $export['requestId']),
                'evidenceType' => 'export_bundle',
                'reference' => (string) ($export['reference'] ?? $export['requestId']),
                'title' => 'Privacy subject export · ' . str_replace('_', ' ', (string) ($export['requestType'] ?? 'request')),
                'status' => $status,
                'verified' => !$expired && $releasedAt !== null && $releasedAt !== '',
                'targetType' => 'privacy_request',
                'targetId' => (string) ($export['requestId'] ?? ''),
                'targetLabel' => (string) ($export['reference'] ?? $export['requestId']),
                'app' => 'governance',
                'manifestId' => null,
                'hash' => null,
                'at' => (string) ($export['preparedAt'] ?? ''),
                'expiresAt' => $expiresAt,
                'link' => '#/governance/privacy',
                'details' => [
                    'requestId' => (string) ($export['requestId'] ?? ''),
                    'requestType' => (string) ($export['requestType'] ?? ''),
                    'preparedByName' => (string) ($export['preparedByName'] ?? ''),
                    'releasedAt' => $releasedAt,
                    'releasedByName' => (string) ($export['releasedByName'] ?? ''),
                    'includeInternalNotes' => (bool) ($export['includeInternalNotes'] ?? false),
                    'downloadCount' => (int) ($export['downloadCount'] ?? 0),
                    'lastDownloadedAt' => $export['lastDownloadedAt'] ?? null,
                    'summary' => is_array($export['summary'] ?? null) ? $export['summary'] : [],
                ],
            ];
        }
        return $out;
    }
}
