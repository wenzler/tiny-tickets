<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerEvidenceContractInterface;

/** Doc Drawer-owned adapter for governance evidence snapshots and manifests. */
final class DrawerEvidenceAdapter implements DrawerEvidenceContractInterface
{
    public function __construct(private readonly DrawerService $drawers)
    {
    }

    public function writeGovernanceEvidenceSnapshot(string $tenantId, array $spec, string $actorId, string $actorName): array
    {
        return $this->drawers->writeGovernanceEvidenceSnapshot($tenantId, $spec, $actorId, $actorName);
    }

    public function finalizeGovernanceEvidenceSnapshot(string $tenantId, string $nodeId, string $revisionId, string $note, string $actorId, string $actorName): array
    {
        return $this->drawers->finalizeGovernanceEvidenceSnapshot($tenantId, $nodeId, $revisionId, $note, $actorId, $actorName);
    }

    public function storeGovernanceEvidenceFile(string $tenantId, string $actorId, string $actorName, array $file, string $title = ''): array
    {
        return $this->drawers->storeGovernanceEvidenceFile($tenantId, $actorId, $actorName, $file, $title);
    }

    public function governanceEvidenceManifest(string $tenantId, string $manifestId): ?array
    {
        return $this->drawers->governanceEvidenceManifest($tenantId, $manifestId);
    }

    public function governanceEvidenceManifestBundle(string $tenantId, string $manifestId): array
    {
        return $this->drawers->governanceEvidenceManifestBundle($tenantId, $manifestId);
    }
}
