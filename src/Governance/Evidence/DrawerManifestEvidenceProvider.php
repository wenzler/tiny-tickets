<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Evidence;

use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\GovernanceEvidenceProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\DrawerAccessService;
use TinyTickets\Services\DrawerService;

/** Indexes Doc Drawer signed snapshot manifests visible to the Governance actor. */
final class DrawerManifestEvidenceProvider implements GovernanceEvidenceProviderInterface
{
    public function __construct(
        private readonly DrawerService $drawers,
        private readonly DrawerRepositoryInterface $repo,
        private readonly DrawerAccessService $access,
    ) {
    }

    public function id(): string
    {
        return 'drawer_manifests';
    }

    public function label(): string
    {
        return 'Doc Drawer signed manifests';
    }

    public function app(): string
    {
        return 'doc_drawer';
    }

    public function category(): string
    {
        return 'evidence';
    }

    public function evidence(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $drawers = [];
        foreach ($this->repo->drawersForTenant($tenantId) as $drawer) {
            $drawers[$drawer->id] = $drawer;
        }
        $out = [];
        foreach ($this->drawers->exportManifestsForTenant($tenantId) as $manifest) {
            if (!is_array($manifest) || !isset($manifest['id'])) {
                continue;
            }
            $drawerId = (string) ($manifest['drawerId'] ?? '');
            $drawer = $drawers[$drawerId] ?? null;
            if ($drawer === null || !$this->access->canView($ctx, $drawer)) {
                continue;
            }
            $payload = $this->drawers->governanceEvidenceManifest($tenantId, (string) $manifest['id']);
            if ($payload === null) {
                continue;
            }
            $verification = is_array($payload['verification'] ?? null) ? $payload['verification'] : [];
            $status = (string) ($verification['status'] ?? (($manifest['revokedAt'] ?? null) !== null ? 'revoked' : 'active'));
            $signatures = is_array($manifest['signatures'] ?? null) ? $manifest['signatures'] : [];
            $auditSignatures = 0;
            $cryptoSignatures = 0;
            foreach ($signatures as $signature) {
                if (!is_array($signature) || !empty($signature['revokedAt'])) {
                    continue;
                }
                if (($signature['type'] ?? '') === 'crypto') {
                    $cryptoSignatures++;
                } elseif (($signature['type'] ?? '') === 'audit') {
                    $auditSignatures++;
                }
            }
            $title = (string) ($manifest['title'] ?? $manifest['nodeTitle'] ?? 'Signed snapshot');
            $nodeTitle = (string) ($manifest['nodeTitle'] ?? $title);
            $out[] = [
                'id' => (string) $manifest['id'],
                'evidenceType' => 'manifest',
                'reference' => (string) ($manifest['revisionId'] ?? $manifest['id']),
                'title' => $title,
                'status' => $status,
                'verified' => (bool) ($verification['valid'] ?? false),
                'targetType' => 'drawer_manifest',
                'targetId' => (string) $manifest['id'],
                'targetLabel' => $drawer->key . ' - ' . $nodeTitle . ' - ' . $title,
                'app' => 'doc_drawer',
                'manifestId' => (string) $manifest['id'],
                'hash' => (string) ($manifest['hash'] ?? ''),
                'at' => (string) ($manifest['createdAt'] ?? ''),
                'expiresAt' => null,
                'link' => '#/drawer/pages/' . rawurlencode((string) ($manifest['nodeId'] ?? '')),
                'details' => [
                    'drawerId' => $drawerId,
                    'drawerKey' => $drawer->key,
                    'drawerName' => $drawer->name,
                    'nodeId' => (string) ($manifest['nodeId'] ?? ''),
                    'nodeTitle' => $nodeTitle,
                    'revisionId' => (string) ($manifest['revisionId'] ?? ''),
                    'revisionStatus' => (string) ($manifest['revisionStatus'] ?? ''),
                    'revisionHash' => (string) ($manifest['revisionHash'] ?? ''),
                    'createdByName' => (string) ($manifest['createdByName'] ?? ''),
                    'hasPdf' => is_array($manifest['pdf'] ?? null),
                    'pdfFilename' => is_array($manifest['pdf'] ?? null) ? (string) ($manifest['pdf']['filename'] ?? '') : null,
                    'pdfSha256' => is_array($manifest['pdf'] ?? null) ? (string) ($manifest['pdf']['sha256'] ?? '') : null,
                    'signatureCount' => $auditSignatures + $cryptoSignatures,
                    'auditSignatureCount' => $auditSignatures,
                    'cryptoSignatureCount' => $cryptoSignatures,
                    'validCryptoSignatureCount' => (int) ($verification['validCryptoSignatureCount'] ?? 0),
                    'verified' => (bool) ($verification['valid'] ?? false),
                    'revokedAt' => $manifest['revokedAt'] ?? null,
                    'revokeReason' => $manifest['revokeReason'] ?? null,
                ],
            ];
        }
        return $out;
    }
}
