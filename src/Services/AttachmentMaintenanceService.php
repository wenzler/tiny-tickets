<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AttachmentRepositoryInterface;
use TinyTickets\Support\AttachmentStorage;

/** Safe orphan attachment-blob cleanup. Referenced metadata is never touched. */
final class AttachmentMaintenanceService
{
    public function __construct(
        private readonly AttachmentRepositoryInterface $attachments,
        private readonly AttachmentStorage $storage,
        private readonly ?AttachmentAuditService $audit = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function cleanupOrphans(string $tenantId, bool $dryRun = false, ?string $actorId = null): array
    {
        $referenced = [];
        foreach ($this->attachments->forTenant($tenantId) as $attachment) {
            $app = AttachmentStorage::appForEntityType($attachment->entityType);
            $referenced[$app][$attachment->id] = true;
        }
        $orphans = [];
        $scanned = 0;
        $freed = 0;
        foreach ($this->storage->storedBlobs($tenantId) as $blob) {
            $scanned++;
            if (isset($referenced[$blob['appId']][$blob['id']])) {
                continue;
            }
            $orphans[] = $blob;
            $freed += $blob['sizeBytes'];
            if (!$dryRun) {
                @unlink($blob['path']);
            }
        }
        $result = [
            'tenantId' => $tenantId,
            'dryRun' => $dryRun,
            'scanned' => $scanned,
            'orphanCount' => count($orphans),
            'deleted' => $dryRun ? 0 : count($orphans),
            'freedBytes' => $dryRun ? 0 : $freed,
            'candidateBytes' => $freed,
            'orphans' => array_map(static fn (array $b): array => [
                'id' => $b['id'], 'appId' => $b['appId'], 'sizeBytes' => $b['sizeBytes'],
            ], array_slice($orphans, 0, 200)),
        ];
        if (!$dryRun && $orphans !== []) {
            $this->audit?->record($tenantId, 'orphan_cleanup', null, $actorId, [
                'deleted' => count($orphans), 'freedBytes' => $freed, 'orphanIds' => array_column($orphans, 'id'),
            ]);
        }
        return $result;
    }
}
