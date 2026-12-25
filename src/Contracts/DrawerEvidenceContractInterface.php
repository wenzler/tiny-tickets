<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/** Cross-app governance evidence contract owned by Doc Drawer. */
interface DrawerEvidenceContractInterface
{
    /** @param array<string,mixed> $spec */
    public function writeGovernanceEvidenceSnapshot(string $tenantId, array $spec, string $actorId, string $actorName): array;

    public function finalizeGovernanceEvidenceSnapshot(string $tenantId, string $nodeId, string $revisionId, string $note, string $actorId, string $actorName): array;

    /** @param array<string,mixed> $file */
    public function storeGovernanceEvidenceFile(string $tenantId, string $actorId, string $actorName, array $file, string $title = ''): array;

    public function governanceEvidenceManifest(string $tenantId, string $manifestId): ?array;

    public function governanceEvidenceManifestBundle(string $tenantId, string $manifestId): array;
}
