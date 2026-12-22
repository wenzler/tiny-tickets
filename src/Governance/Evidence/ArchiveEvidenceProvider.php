<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Evidence;

use TinyTickets\Contracts\GovernanceEvidenceProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\DataLifecycleService;

/** Indexes stage-1/stage-2 archive packages and destruction tombstones as retention evidence. */
final class ArchiveEvidenceProvider implements GovernanceEvidenceProviderInterface
{
    public function __construct(private readonly DataLifecycleService $lifecycle)
    {
    }

    public function id(): string
    {
        return 'archive_packages';
    }

    public function label(): string
    {
        return 'Archive packages & tombstones';
    }

    public function app(): string
    {
        return 'governance';
    }

    public function category(): string
    {
        return 'retention';
    }

    public function evidence(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $out = [];
        foreach ($this->lifecycle->stage1Entries($tenantId) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $objectType = (string) ($entry['objectType'] ?? '');
            $label = (string) ($entry['label'] ?? $entry['objectId'] ?? $entry['id'] ?? '');
            $checksum = (string) ($entry['checksum'] ?? '');
            $out[] = [
                'id' => 'stage1:' . (string) ($entry['id'] ?? $entry['objectId'] ?? $label),
                'evidenceType' => 'archive_package',
                'reference' => (string) ($entry['id'] ?? $entry['objectId'] ?? ''),
                'title' => 'Stage-1 archive package · ' . str_replace('_', ' ', $objectType) . ' · ' . $label,
                'status' => !empty($entry['anonymisedAt']) ? 'anonymised' : 'archived_stage1',
                'verified' => $checksum !== '',
                'targetType' => 'archive_entry',
                'targetId' => (string) ($entry['id'] ?? $entry['objectId'] ?? ''),
                'targetLabel' => str_replace('_', ' ', $objectType) . ' · ' . $label,
                'app' => (string) ($entry['provider'] ?? 'governance'),
                'manifestId' => null,
                'hash' => $checksum,
                'at' => (string) ($entry['archivedAt'] ?? $entry['stage1EnteredAt'] ?? ''),
                'expiresAt' => null,
                'link' => '#/governance',
                'details' => [
                    'objectType' => $objectType,
                    'objectId' => (string) ($entry['objectId'] ?? ''),
                    'label' => $label,
                    'provider' => (string) ($entry['provider'] ?? ''),
                    'archiveYear' => (string) ($entry['archiveYear'] ?? ''),
                    'stage1EnteredAt' => (string) ($entry['stage1EnteredAt'] ?? ''),
                    'checksum' => $checksum,
                    'anonymisedAt' => $entry['anonymisedAt'] ?? null,
                ],
            ];
        }
        foreach ($this->lifecycle->stage2Entries($tenantId) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $objectType = (string) ($entry['objectType'] ?? '');
            $label = (string) ($entry['label'] ?? $entry['objectId'] ?? $entry['id'] ?? '');
            $checksum = (string) ($entry['checksum'] ?? '');
            $destructionStatus = (string) ($entry['destructionStatus'] ?? 'retained');
            $status = !empty($entry['anonymisedAt']) ? 'anonymised' : $destructionStatus;
            $out[] = [
                'id' => 'stage2:' . (string) ($entry['id'] ?? $entry['objectId'] ?? $label),
                'evidenceType' => 'archive_package',
                'reference' => (string) ($entry['id'] ?? $entry['objectId'] ?? ''),
                'title' => 'Stage-2 cold package · ' . str_replace('_', ' ', $objectType) . ' · ' . $label,
                'status' => $status,
                'verified' => $checksum !== '',
                'targetType' => 'archive_entry',
                'targetId' => (string) ($entry['id'] ?? $entry['objectId'] ?? ''),
                'targetLabel' => str_replace('_', ' ', $objectType) . ' · ' . $label,
                'app' => (string) ($entry['provider'] ?? 'governance'),
                'manifestId' => null,
                'hash' => $checksum,
                'at' => (string) ($entry['stage2EnteredAt'] ?? ''),
                'expiresAt' => null,
                'link' => '#/governance',
                'details' => [
                    'objectType' => $objectType,
                    'objectId' => (string) ($entry['objectId'] ?? ''),
                    'label' => $label,
                    'provider' => (string) ($entry['provider'] ?? ''),
                    'storageKey' => (string) ($entry['storageKey'] ?? ''),
                    'checksum' => $checksum,
                    'destructionStatus' => $destructionStatus,
                    'pendingDestruction' => (bool) ($entry['pendingDestruction'] ?? false),
                    'blockedByHolds' => is_array($entry['blockedByHolds'] ?? null) ? $entry['blockedByHolds'] : [],
                    'anonymisedAt' => $entry['anonymisedAt'] ?? null,
                ],
            ];
        }
        foreach ($this->lifecycle->tombstones($tenantId) as $tombstone) {
            if (!is_array($tombstone)) {
                continue;
            }
            $objectType = (string) ($tombstone['objectType'] ?? '');
            $label = (string) ($tombstone['label'] ?? $tombstone['objectId'] ?? $tombstone['id'] ?? '');
            $checksum = (string) ($tombstone['checksum'] ?? '');
            $out[] = [
                'id' => 'tombstone:' . (string) ($tombstone['id'] ?? $tombstone['objectId'] ?? $label),
                'evidenceType' => 'destruction_tombstone',
                'reference' => (string) ($tombstone['id'] ?? $tombstone['objectId'] ?? ''),
                'title' => 'Destruction tombstone · ' . str_replace('_', ' ', $objectType) . ' · ' . $label,
                'status' => 'tombstone',
                'verified' => $checksum !== '',
                'targetType' => 'destruction_tombstone',
                'targetId' => (string) ($tombstone['id'] ?? $tombstone['objectId'] ?? ''),
                'targetLabel' => str_replace('_', ' ', $objectType) . ' · ' . $label,
                'app' => 'governance',
                'manifestId' => null,
                'hash' => $checksum,
                'at' => (string) ($tombstone['expiredAt'] ?? $tombstone['createdAt'] ?? ''),
                'expiresAt' => null,
                'link' => '#/governance',
                'details' => [
                    'objectType' => $objectType,
                    'objectId' => (string) ($tombstone['objectId'] ?? ''),
                    'label' => $label,
                    'stage' => (string) ($tombstone['stage'] ?? ''),
                    'mode' => (string) ($tombstone['mode'] ?? 'tombstone'),
                    'checksum' => $checksum,
                ],
            ];
        }
        return $out;
    }
}
