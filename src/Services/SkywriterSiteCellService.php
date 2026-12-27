<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Domain\DomainEventSanitizer;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterSiteCellDTO;
use TinyTickets\Dto\SkywriterSiteDTO;
use TinyTickets\Dto\SkywriterSiteSnapshotDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Platform-scoped site-cell metadata, signed desired snapshots, autonomy
 * projections and multi-site relay topology. Core stores and validates only
 * bounded metadata; external site cells/control planes perform real runtime
 * reconciliation and PKI/enrollment operations.
 */
final class SkywriterSiteCellService
{
    private ?SkywriterIdentityService $identity = null;

    public function setIdentityService(SkywriterIdentityService $identity): void
    {
        $this->identity = $identity;
    }

    public function __construct(
        private readonly SkywriterRepositoryInterface $repo,
        private readonly SkywriterService $skywriter,
        private readonly ItsmConfig $config,
        private readonly WorkspacePluginService $plugins,
        private readonly AuthorizationService $authorization,
        private readonly DomainEventPipeline $domainEvents,
        private readonly bool $readOnly = false,
    ) {
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = $this->config->get('skywriter', []);
        return is_array($raw) ? $raw : [];
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        $raw = $this->config()['siteCells'] ?? [];
        return is_array($raw) ? $raw : [];
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(AuthContextDTO $ctx): void
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Skywriter site cells cannot be changed.', 'read_only');
        }
        $this->skywriter->assertControlPlaneAvailable($ctx);
    }

    private function assertCan(AuthContextDTO $ctx, string $objectType, string $operation, string $id = 'site_cells', string $siteId = ''): void
    {
        $object = $objectType === 'skywriter_site_snapshot'
            ? SkywriterPolicies::siteSnapshotObject(['id' => $id, 'siteId' => $siteId])
            : SkywriterPolicies::siteCellObject(['id' => $id, 'siteId' => $siteId]);
        if (!$this->authorization->can($ctx, $objectType, $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter site cells.');
        }
    }

    private function findCellOrFail(string $id): SkywriterSiteCellDTO
    {
        $cell = $this->repo->findSiteCell(trim($id));
        if ($cell === null) {
            throw HttpException::notFound('Skywriter site cell not found.', 'skywriter_site_cell_not_found');
        }
        return $cell;
    }

    private function findSiteOrFail(string $id): SkywriterSiteDTO
    {
        $site = $this->repo->findSite(trim($id));
        if ($site === null) {
            throw HttpException::notFound('Skywriter site not found.', 'skywriter_site_not_found');
        }
        return $site;
    }

    /** @return array<string, mixed> */
    public function listSiteCells(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'skywriter_site_cell', 'read');
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $role = trim((string) ($filters['role'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $siteNames = [];
        foreach ($this->repo->sites() as $site) {
            $siteNames[$site->id] = $site->name;
        }
        $items = [];
        foreach ($this->repo->siteCells() as $cell) {
            if ($siteId !== '' && $cell->siteId !== $siteId) continue;
            if ($status !== '' && $cell->status !== $status) continue;
            if ($role !== '' && $cell->role !== $role) continue;
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [$cell->id, $cell->name, $cell->siteId, $siteNames[$cell->siteId] ?? '', $cell->role, $cell->status, $cell->autonomyMode, $cell->upstreamCellId]));
                if (!str_contains($haystack, $search)) continue;
            }
            $items[] = $this->cellView($ctx, $cell);
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['siteId' => $siteId, 'status' => $status, 'role' => $role, 'search' => $search],
            'permissions' => [
                'canManageSiteCells' => $this->authorization->can($ctx, 'skywriter_site_cell', 'create', SkywriterPolicies::siteCellObject(['id' => 'new', 'siteId' => $siteId])),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function showSiteCell(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $cell = $this->findCellOrFail($id);
        $this->assertCan($ctx, 'skywriter_site_cell', 'read', $cell->id, $cell->siteId);
        return $this->cellView($ctx, $cell);
    }

    /** @return array<string, mixed> */
    public function createSiteCell(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $this->assertCan($ctx, 'skywriter_site_cell', 'create', 'new', trim((string) ($input['siteId'] ?? '')));
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SITE_CELLS);
        $this->assertNoSecretInput($input);
        $errors = [];
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $site = null;
        if ($siteId === '' || ($site = $this->repo->findSite($siteId)) === null) {
            $errors['siteId'] = 'Choose an existing Skywriter site.';
        }
        $normalized = $this->normalizeCellFields($ctx, $input, null, $site, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->assertTopology($ctx, '', $normalized['siteId'], $normalized['role'], $normalized['upstreamCellId'], $normalized['snapshotTargets']);
        if ($normalized['role'] === 'primary') {
            foreach ($this->repo->siteCells() as $existing) {
                if ($existing->siteId === $normalized['siteId'] && $existing->role === 'primary' && $existing->status !== 'revoked') {
                    throw HttpException::conflict('This Skywriter site already has an active primary site cell.', 'site_cell_exists', ['siteId' => $normalized['siteId'], 'cellId' => $existing->id]);
                }
            }
        }
        $now = Dates::now();
        $cell = new SkywriterSiteCellDTO(
            id: Ids::new('swcell'),
            siteId: $normalized['siteId'],
            name: $normalized['name'],
            role: $normalized['role'],
            status: 'pending',
            agentVersion: $normalized['agentVersion'],
            apiVersion: $normalized['apiVersion'],
            apiContractVersion: $normalized['apiContractVersion'],
            protocol: $normalized['protocol'],
            autonomyMode: $normalized['autonomyMode'],
            maxOfflineSeconds: $normalized['maxOfflineSeconds'],
            upstreamCellId: $normalized['upstreamCellId'],
            snapshotTargets: $normalized['snapshotTargets'],
            allowedSharedScopes: $normalized['allowedSharedScopes'],
            capabilities: $normalized['capabilities'],
            secretRefIds: $normalized['secretRefIds'],
            createdBy: $ctx->actorId() ?? '',
            updatedBy: $ctx->actorId() ?? '',
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveSiteCell($cell);
        $this->publish($ctx, 'site_cell.created', $this->cellEventPayload($cell), 'site-cell-created-' . $cell->id);
        return $this->cellView($ctx, $cell);
    }

    /** @return array<string, mixed> */
    public function updateSiteCell(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $cell = $this->findCellOrFail($id);
        $this->assertCan($ctx, 'skywriter_site_cell', 'update', $cell->id, $cell->siteId);
        $this->assertNoSecretInput($input);
        if ($cell->status === 'revoked') {
            throw HttpException::conflict('Revoked Skywriter site cells cannot be updated.', 'site_cell_revoked', ['cellId' => $cell->id]);
        }
        if (array_key_exists('siteId', $input) && trim((string) $input['siteId']) !== '' && trim((string) $input['siteId']) !== $cell->siteId) {
            throw HttpException::validation(['siteId' => 'Site-cell site binding is immutable; create a new cell for another site.']);
        }
        $site = $this->repo->findSite($cell->siteId);
        $errors = [];
        $normalized = $this->normalizeCellFields($ctx, $input, $cell, $site, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->assertTopology($ctx, $cell->id, $cell->siteId, $normalized['role'], $normalized['upstreamCellId'], $normalized['snapshotTargets']);
        if ($normalized['role'] === 'primary' && $cell->role !== 'primary') {
            foreach ($this->repo->siteCells() as $existing) {
                if ($existing->id !== $cell->id && $existing->siteId === $cell->siteId && $existing->role === 'primary' && $existing->status !== 'revoked') {
                    throw HttpException::conflict('This Skywriter site already has an active primary site cell.', 'site_cell_exists', ['siteId' => $cell->siteId, 'cellId' => $existing->id]);
                }
            }
        }
        $previousUpstream = $cell->upstreamCellId;
        $previousTargets = $cell->snapshotTargets;
        $cell->name = $normalized['name'];
        $cell->role = $normalized['role'];
        $cell->agentVersion = $normalized['agentVersion'];
        $cell->apiVersion = $normalized['apiVersion'];
        $cell->apiContractVersion = $normalized['apiContractVersion'];
        $cell->protocol = $normalized['protocol'];
        $cell->autonomyMode = $normalized['autonomyMode'];
        $cell->maxOfflineSeconds = $normalized['maxOfflineSeconds'];
        $cell->upstreamCellId = $normalized['upstreamCellId'];
        $cell->snapshotTargets = $normalized['snapshotTargets'];
        $cell->allowedSharedScopes = $normalized['allowedSharedScopes'];
        $cell->capabilities = $normalized['capabilities'];
        $cell->secretRefIds = $normalized['secretRefIds'];
        $cell->updatedBy = $ctx->actorId() ?? '';
        $cell->updatedAt = Dates::now();
        $this->repo->saveSiteCell($cell);
        $this->publish($ctx, 'site_cell.updated', $this->cellEventPayload($cell), 'site-cell-updated-' . $cell->id . '-' . $cell->updatedAt);
        if ($previousUpstream !== $cell->upstreamCellId || $previousTargets !== $cell->snapshotTargets) {
            $this->publish($ctx, 'site_cell.relay_changed', $this->cellEventPayload($cell) + ['upstreamCellId' => $cell->upstreamCellId, 'snapshotTargets' => $cell->snapshotTargets], 'site-cell-relay-changed-' . $cell->id . '-' . $cell->updatedAt);
        }
        return $this->cellView($ctx, $cell);
    }

    /** @return array<string, mixed> */
    public function enrollSiteCell(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $cell = $this->findCellOrFail($id);
        $this->assertCan($ctx, 'skywriter_site_cell', 'enroll', $cell->id, $cell->siteId);
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SITE_CELLS);
        $this->assertNoSecretInput($input);
        if ($cell->status === 'revoked') {
            throw HttpException::conflict('Revoked Skywriter site cells cannot be enrolled.', 'site_cell_revoked', ['cellId' => $cell->id]);
        }
        if (!in_array($cell->status, ['pending'], true)) {
            return $this->cellView($ctx, $cell) + ['idempotentReplay' => true];
        }
        $this->assertSiteStillExists($cell->siteId);
        $this->assertSiteNotFenced($cell->siteId);
        $result = $this->skywriter->providerClient($ctx)->enrollSiteCell([
            'action' => 'enroll',
            'cellId' => $cell->id,
            'siteId' => $cell->siteId,
            'role' => $cell->role,
            'protocol' => $cell->protocol,
            'capabilities' => $cell->capabilities,
            'upstreamCellId' => $cell->upstreamCellId,
            'rotationSerial' => max(1, $cell->rotationSerial + 1),
        ]);
        if (($result['accepted'] ?? false) !== true) {
            throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider rejected site-cell enrollment.');
        }
        $now = Dates::now();
        $this->assertTransition($cell->status, 'enrolled');
        $cell->status = 'enrolled';
        $cell->protocol = trim((string) ($result['protocol'] ?? $cell->protocol));
        $cell->rotationSerial = max(0, (int) ($result['rotationSerial'] ?? ($cell->rotationSerial + 1)));
        $cell->agentVersion = trim((string) ($input['agentVersion'] ?? $cell->agentVersion));
        $cell->enrolledAt = $cell->enrolledAt ?? $now;
        $cell->lastError = null;
        $cell->updatedBy = $ctx->actorId() ?? '';
        $cell->updatedAt = $now;
        $this->repo->saveSiteCell($cell);
        $this->publish($ctx, 'site_cell.enrolled', $this->cellEventPayload($cell) + ['signingKeyRef' => (string) ($result['signingKeyRef'] ?? '')], 'site-cell-enrolled-' . $cell->id . '-' . $cell->rotationSerial);
        if ($this->identity !== null && is_array($result['certificate'] ?? null)) {
            try { $this->identity->syncSiteCellCertificateIssued($ctx, $cell->id, $result['certificate'], ''); } catch (\Throwable) {}
        }
        return $this->cellView($ctx, $cell);
    }

    /** @return array<string, mixed> */
    public function rotateSiteCell(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $cell = $this->findCellOrFail($id);
        $this->assertCan($ctx, 'skywriter_site_cell', 'rotate', $cell->id, $cell->siteId);
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SITE_CELLS);
        $this->assertNoSecretInput($input);
        if ($cell->status === 'revoked') {
            throw HttpException::conflict('Revoked Skywriter site cells cannot be rotated.', 'site_cell_revoked', ['cellId' => $cell->id]);
        }
        $this->assertSiteStillExists($cell->siteId);
        $this->assertSiteNotFenced($cell->siteId);
        $rotation = max($cell->rotationSerial + 1, 1);
        $result = $this->skywriter->providerClient($ctx)->enrollSiteCell([
            'action' => 'rotate',
            'cellId' => $cell->id,
            'siteId' => $cell->siteId,
            'role' => $cell->role,
            'protocol' => $cell->protocol,
            'status' => $cell->status === 'pending' ? 'pending' : $cell->status,
            'rotationSerial' => $rotation,
        ]);
        if (($result['accepted'] ?? false) !== true) {
            throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider rejected site-cell rotation.');
        }
        $now = Dates::now();
        $cell->rotationSerial = max($rotation, (int) ($result['rotationSerial'] ?? $rotation));
        $cell->rotatedAt = $now;
        $cell->lastError = null;
        $cell->updatedBy = $ctx->actorId() ?? '';
        $cell->updatedAt = $now;
        $this->repo->saveSiteCell($cell);
        $this->publish($ctx, 'site_cell.rotated', $this->cellEventPayload($cell) + ['rotationSerial' => $cell->rotationSerial, 'rotatedAt' => $now], 'site-cell-rotated-' . $cell->id . '-' . $cell->rotationSerial);
        if ($this->identity !== null && is_array($result['certificate'] ?? null)) {
            try { $this->identity->syncSiteCellCertificateIssued($ctx, $cell->id, $result['certificate'], ''); } catch (\Throwable) {}
        }
        return $this->cellView($ctx, $cell);
    }

    /** @return array<string, mixed> */
    public function revokeSiteCell(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $cell = $this->findCellOrFail($id);
        $this->assertCan($ctx, 'skywriter_site_cell', 'revoke', $cell->id, $cell->siteId);
        $this->assertNoSecretInput($input);
        if ($cell->status === 'revoked') {
            return $this->cellView($ctx, $cell) + ['idempotentReplay' => true];
        }
        $now = Dates::now();
        $this->assertTransition($cell->status, 'revoked');
        $cell->status = 'revoked';
        $cell->revokedAt = $now;
        $cell->lastError = trim((string) ($input['reason'] ?? '')) !== '' ? $this->safeError((string) $input['reason']) : 'Site cell revoked.';
        $cell->updatedBy = $ctx->actorId() ?? '';
        $cell->updatedAt = $now;
        $this->repo->saveSiteCell($cell);
        $this->publish($ctx, 'site_cell.revoked', $this->cellEventPayload($cell), 'site-cell-revoked-' . $cell->id . '-' . $now);
        if ($this->identity !== null) {
            try { $this->identity->syncTargetRevoked($ctx, 'site_cell', $cell->id, $cell->lastError ?: 'Site cell revoked.'); } catch (\Throwable) {}
        }
        return $this->cellView($ctx, $cell);
    }

    /** @return array<string, mixed> */
    public function heartbeatSiteCell(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $cell = $this->findCellOrFail($id);
        $this->assertCan($ctx, 'skywriter_site_cell', 'heartbeat', $cell->id, $cell->siteId);
        $this->assertNoSecretInput($input);
        return $this->recordHeartbeat($ctx, $cell, $input, false);
    }

    /** @return array<string, mixed> */
    public function refreshSiteCellStatus(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $cell = $this->findCellOrFail($id);
        $this->assertCan($ctx, 'skywriter_site_cell', 'refresh', $cell->id, $cell->siteId);
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SITE_CELLS);
        if ($cell->status === 'revoked') {
            throw HttpException::conflict('Revoked Skywriter site cells cannot refresh status.', 'site_cell_revoked', ['cellId' => $cell->id]);
        }
        if ($cell->status === 'pending') {
            throw HttpException::conflict('Enroll this Skywriter site cell before refreshing status.', 'site_cell_not_enrolled', ['cellId' => $cell->id]);
        }
        $this->assertSiteNotFenced($cell->siteId);
        $result = $this->skywriter->providerClient($ctx)->getSiteCellStatus([
            'cellId' => $cell->id,
            'siteId' => $cell->siteId,
            'status' => $cell->status === 'enrolled' ? 'online' : $cell->status,
        ]);
        $status = strtolower(trim((string) ($result['status'] ?? 'online')));
        $observedAt = trim((string) ($result['observedAt'] ?? Dates::now()));
        $details = is_array($result['details'] ?? null) ? $result['details'] : [];
        return $this->recordHeartbeat($ctx, $cell, ['status' => $status, 'observedAt' => $observedAt, 'lastLocalReconcileAt' => $cell->lastLocalReconcileAt, 'bufferedEvents' => $cell->bufferedEvents, 'lastRelayStatus' => $cell->lastRelayStatus] + $details, false);
    }

    /** @return array<string, mixed> */
    public function syncSiteCell(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $cell = $this->findCellOrFail($id);
        $this->assertCan($ctx, 'skywriter_site_cell', 'sync', $cell->id, $cell->siteId);
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SITE_CELLS);
        $this->assertNoSecretInput($input);
        $this->assertSiteNotFenced($cell->siteId);
        if ($cell->status === 'revoked') {
            throw HttpException::conflict('Revoked Skywriter site cells cannot sync snapshots.', 'site_cell_revoked', ['cellId' => $cell->id]);
        }
        if ($cell->status === 'pending') {
            throw HttpException::conflict('Enroll this Skywriter site cell before syncing a snapshot.', 'site_cell_not_enrolled', ['cellId' => $cell->id]);
        }
        $snapshotId = trim((string) ($input['snapshotId'] ?? ''));
        $snapshot = null;
        if ($snapshotId !== '') {
            $snapshot = $this->repo->findSiteSnapshotForSite($cell->siteId, $snapshotId);
            if ($snapshot === null) {
                throw HttpException::notFound('Skywriter site snapshot not found for this site.', 'skywriter_site_snapshot_not_found');
            }
        } else {
            foreach ($this->repo->siteSnapshots($cell->siteId) as $candidate) {
                if ($candidate->status === 'active') {
                    $snapshot = $candidate;
                    break;
                }
            }
            if ($snapshot === null) {
                throw HttpException::notFound('No active Skywriter site snapshot is available.', 'skywriter_site_snapshot_not_found');
            }
        }
        if ($snapshot->status !== 'active') {
            throw HttpException::conflict('Only active Skywriter site snapshots can be synced.', 'snapshot_stale', ['snapshotId' => $snapshot->id, 'status' => $snapshot->status]);
        }
        if (array_key_exists('digest', $input)) {
            $provided = trim((string) $input['digest']);
            if ($provided !== '' && !hash_equals($snapshot->digest, $provided)) {
                throw HttpException::conflict('The supplied snapshot digest does not match the stored signed snapshot.', 'snapshot_digest_mismatch', ['snapshotId' => $snapshot->id]);
            }
        }
        if (array_key_exists('generation', $input)) {
            $providedGeneration = max(0, (int) $input['generation']);
            if ($providedGeneration !== $snapshot->generation) {
                throw HttpException::conflict('The supplied snapshot generation does not match the stored signed snapshot.', 'snapshot_generation_mismatch', ['snapshotId' => $snapshot->id, 'expectedGeneration' => $snapshot->generation, 'receivedGeneration' => $providedGeneration]);
            }
        }
        $validated = $this->validateSnapshotMetadata($ctx, $snapshot, true);
        if ($cell->lastSnapshotId !== '' && $cell->lastSnapshotId === $snapshot->id) {
            throw HttpException::conflict('This Skywriter site snapshot has already been applied to the cell.', 'snapshot_replayed', ['snapshotId' => $snapshot->id]);
        }
        if ($cell->lastSnapshotGeneration > 0 && $snapshot->generation <= $cell->lastSnapshotGeneration) {
            throw HttpException::conflict('The Skywriter site snapshot is older than the cell snapshot generation.', 'snapshot_stale', ['cellGeneration' => $cell->lastSnapshotGeneration, 'receivedGeneration' => $snapshot->generation]);
        }
        $providerResult = $this->skywriter->providerClient($ctx)->getDesiredSnapshot([
            'siteId' => $cell->siteId,
            'cellId' => $cell->id,
            'snapshotId' => $snapshot->id,
            'generation' => $snapshot->generation,
            'manifest' => $snapshot->manifest,
            'digest' => $snapshot->digest,
            'issuedAt' => $snapshot->issuedAt,
            'validUntil' => $snapshot->validUntil,
            'signingKeyId' => $snapshot->signingKeyId,
            'signingAlgorithm' => $snapshot->signingAlgorithm,
            'resourceCounts' => $snapshot->resourceCounts,
        ]);
        if (($providerResult['accepted'] ?? true) === false || trim((string) ($providerResult['error'] ?? '')) !== '') {
            throw new HttpException(502, 'provider_snapshot_rejected', 'The Skywriter provider rejected the desired snapshot hand-off.', ['error' => $this->safeError((string) ($providerResult['error'] ?? ''))]);
        }
        if (isset($providerResult['digest']) && trim((string) $providerResult['digest']) !== '' && !hash_equals($snapshot->digest, trim((string) $providerResult['digest']))) {
            throw HttpException::conflict('The provider snapshot digest does not match the stored signed snapshot.', 'snapshot_digest_mismatch', ['snapshotId' => $snapshot->id]);
        }
        if (isset($providerResult['generation']) && (int) $providerResult['generation'] !== $snapshot->generation) {
            throw HttpException::conflict('The provider snapshot generation does not match the stored signed snapshot.', 'snapshot_stale', ['snapshotId' => $snapshot->id]);
        }
        $now = Dates::now();
        $cell->lastSnapshotId = $snapshot->id;
        $cell->lastSnapshotGeneration = $snapshot->generation;
        $cell->lastSnapshotDigest = $snapshot->digest;
        $cell->lastSnapshotIssuedAt = $snapshot->issuedAt;
        $cell->lastSnapshotValidUntil = $snapshot->validUntil;
        $cell->lastError = null;
        $cell->updatedBy = $ctx->actorId() ?? '';
        $cell->updatedAt = $now;
        $this->repo->saveSiteCell($cell);
        $this->publish($ctx, 'site_cell.synced', $this->cellEventPayload($cell) + [
            'snapshotId' => $snapshot->id,
            'generation' => $snapshot->generation,
            'digest' => $snapshot->digest,
            'keyId' => $snapshot->signingKeyId,
            'algorithm' => $snapshot->signingAlgorithm,
        ], 'site-cell-synced-' . $cell->id . '-' . $snapshot->id);
        $this->publish($ctx, 'site.snapshot_verified', $this->snapshotEventPayload($snapshot) + ['cellId' => $cell->id, 'verifiedAt' => $now], 'site-snapshot-verified-' . $snapshot->id . '-' . $cell->id);
        return $this->cellView($ctx, $cell);
    }

    /** @return array<string, mixed> */
    public function relayAckSiteCell(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $cell = $this->findCellOrFail($id);
        $this->assertCan($ctx, 'skywriter_site_cell', 'relay_ack', $cell->id, $cell->siteId);
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SITE_CELLS);
        $this->assertNoSecretInput($input);
        $this->assertSiteNotFenced($cell->siteId);
        if ($cell->status === 'revoked' || $cell->status === 'pending') {
            throw HttpException::conflict('This Skywriter site cell cannot acknowledge relay snapshots in its current state.', 'invalid_site_cell_transition', ['cellId' => $cell->id, 'status' => $cell->status]);
        }
        $snapshotId = trim((string) ($input['snapshotId'] ?? ''));
        $sourceCellId = trim((string) ($input['sourceCellId'] ?? ''));
        $snapshot = $this->repo->findSiteSnapshotForSite($cell->siteId, $snapshotId);
        if ($snapshotId === '' || $snapshot === null) {
            throw HttpException::notFound('Skywriter site snapshot not found for this cell site.', 'skywriter_site_snapshot_not_found');
        }
        if ($sourceCellId === '') {
            $sourceCellId = $cell->upstreamCellId;
        }
        $source = $sourceCellId !== '' ? $this->repo->findSiteCell($sourceCellId) : null;
        if ($source === null) {
            throw HttpException::validation(['sourceCellId' => 'Choose an existing source site cell.']);
        }
        $related = $cell->upstreamCellId === $source->id
            || in_array($cell->id, $source->snapshotTargets, true)
            || in_array($source->id, $cell->snapshotTargets, true);
        if (!$related) {
            throw HttpException::conflict('The source cell is not connected to this cell by the relay topology.', 'relay_topology_invalid', ['cellId' => $cell->id, 'sourceCellId' => $source->id]);
        }
        $validated = $this->validateSnapshotMetadata($ctx, $snapshot, false);
        $ackAt = Dates::now();
        $inputAck = trim((string) ($input['acknowledgedAt'] ?? ''));
        if ($inputAck !== '') {
            $errors = [];
            $ackAt = $this->normalizeTimestamp($inputAck, 'acknowledgedAt', $errors);
            if ($errors !== []) throw HttpException::validation($errors);
        }
        $lag = max(0, (int) ($input['relayLagSeconds'] ?? max(0, time() - (int) strtotime($snapshot->issuedAt))));
        $result = $this->skywriter->providerClient($ctx)->acknowledgeRelay([
            'cellId' => $cell->id,
            'siteId' => $cell->siteId,
            'sourceCellId' => $source->id,
            'snapshotId' => $snapshot->id,
            'generation' => $snapshot->generation,
            'digest' => $snapshot->digest,
        ]);
        if (($result['accepted'] ?? false) !== true) {
            throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider rejected the relay acknowledgement.');
        }
        $now = Dates::now();
        $cell->lastRelayStatus = 'acknowledged';
        $cell->lastRelaySnapshotId = $snapshot->id;
        $cell->lastRelayGeneration = $snapshot->generation;
        $cell->lastRelayAcknowledgedAt = $ackAt;
        $cell->relayLagSeconds = min(86400, $lag);
        $cell->updatedBy = $ctx->actorId() ?? '';
        $cell->updatedAt = $now;
        $this->repo->saveSiteCell($cell);
        $this->publish($ctx, 'site_cell.relay_acknowledged', $this->cellEventPayload($cell) + [
            'sourceCellId' => $source->id,
            'snapshotId' => $snapshot->id,
            'generation' => $snapshot->generation,
            'digest' => $snapshot->digest,
            'acknowledgedAt' => $ackAt,
            'relayLagSeconds' => $cell->relayLagSeconds,
        ], 'site-cell-relay-ack-' . $cell->id . '-' . $snapshot->id . '-' . $ackAt);
        return $this->cellView($ctx, $cell);
    }

    /** @return array<string, mixed> */
    public function listSiteSnapshots(AuthContextDTO $ctx, string $siteId): array
    {
        $this->requireEnabled($ctx);
        $site = $this->findSiteOrFail($siteId);
        $this->assertCan($ctx, 'skywriter_site_snapshot', 'read', 'site_snapshots', $site->id);
        $items = array_map(fn (SkywriterSiteSnapshotDTO $snapshot): array => $this->snapshotView($ctx, $snapshot), $this->repo->siteSnapshots($site->id));
        return [
            'items' => $items,
            'total' => count($items),
            'siteId' => $site->id,
            'permissions' => ['canManage' => $this->authorization->can($ctx, 'skywriter_site_snapshot', 'create', SkywriterPolicies::siteSnapshotObject(['id' => 'new', 'siteId' => $site->id]))],
        ];
    }

    /** @return array<string, mixed> */
    public function showSiteSnapshot(AuthContextDTO $ctx, string $siteId, string $snapshotId): array
    {
        $this->requireEnabled($ctx);
        $site = $this->findSiteOrFail($siteId);
        $this->assertCan($ctx, 'skywriter_site_snapshot', 'read', $snapshotId, $site->id);
        $snapshot = $this->findSnapshotForSiteOrFail($site->id, $snapshotId);
        return $this->snapshotView($ctx, $snapshot);
    }

    /** @return array<string, mixed> */
    public function createSiteSnapshot(AuthContextDTO $ctx, string $siteId, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable($ctx);
        $site = $this->findSiteOrFail($siteId);
        $this->assertCan($ctx, 'skywriter_site_snapshot', 'create', 'new', $site->id);
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SITE_CELLS);
        $this->assertNoSecretInput($input);
        $errors = [];
        $existing = $this->repo->siteSnapshots($site->id);
        $maxGeneration = 0;
        foreach ($existing as $row) {
            $maxGeneration = max($maxGeneration, $row->generation);
        }
        $generation = array_key_exists('generation', $input) && $input['generation'] !== '' && $input['generation'] !== null
            ? (int) $input['generation']
            : $maxGeneration + 1;
        if ($generation < 1) {
            $errors['generation'] = 'Snapshot generation must be a positive whole number.';
        } elseif ($generation <= $maxGeneration) {
            throw HttpException::conflict('Snapshot generation must increase monotonically for this site.', 'snapshot_stale', ['latestGeneration' => $maxGeneration, 'receivedGeneration' => $generation]);
        }
        $now = Dates::now();
        $issuedAt = array_key_exists('issuedAt', $input) && trim((string) $input['issuedAt']) !== ''
            ? $this->normalizeTimestamp((string) $input['issuedAt'], 'issuedAt', $errors)
            : $now;
        $maxTtl = max(1, min(2592000, (int) ($this->settings()['maxSnapshotTtlSeconds'] ?? 2592000)));
        $ttl = (int) ($this->settings()['snapshotTtlSeconds'] ?? 86400);
        if (array_key_exists('validForSeconds', $input) && $input['validForSeconds'] !== '' && $input['validForSeconds'] !== null) {
            $ttl = (int) $input['validForSeconds'];
            if ($ttl < 1 || $ttl > $maxTtl) {
                $errors['validForSeconds'] = 'Snapshot validity must be between 1 and ' . $maxTtl . ' seconds.';
            }
        }
        if (array_key_exists('validUntil', $input) && trim((string) $input['validUntil']) !== '') {
            $validUntil = $this->normalizeTimestamp((string) $input['validUntil'], 'validUntil', $errors);
        } else {
            $validUntil = Dates::addSeconds($issuedAt, max(1, min($maxTtl, $ttl)));
        }
        if (isset($errors['issuedAt']) || isset($errors['validUntil'])) {
            throw HttpException::validation($errors);
        }
        $span = Dates::diffMs($issuedAt, $validUntil);
        if ($span <= 0) {
            $errors['validUntil'] = 'Snapshot valid-until must be after issued-at.';
        } elseif ($span > $maxTtl * 1000) {
            $errors['validUntil'] = 'Snapshot validity may span at most ' . $maxTtl . ' seconds.';
        }
        if (strtotime($issuedAt) > time() + max(0, (int) ($this->settings()['heartbeatFutureSkewSeconds'] ?? 300))) {
            $errors['issuedAt'] = 'Snapshot issued-at is too far in the future.';
        }
        $metadata = is_array($input['metadata'] ?? null) ? DomainEventSanitizer::sanitizePayload($input['metadata']) : [];
        if (strlen((string) json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > max(256, min(16384, (int) ($this->settings()['maxMetadataBytes'] ?? 2048)))) {
            $errors['metadata'] = 'Snapshot metadata is too large.';
        }
        $signingAlgorithm = trim((string) ($input['signingAlgorithm'] ?? ($this->settings()['defaultSigningAlgorithm'] ?? 'mock-sha256')));
        if (!in_array($signingAlgorithm, $this->configIds('siteCellSnapshotAlgorithms'), true)) {
            $errors['signingAlgorithm'] = 'Select a valid snapshot signing algorithm.';
        }
        $signingKeyId = trim((string) ($input['signingKeyId'] ?? ($this->settings()['defaultSigningKeyId'] ?? 'local-mock-site-snapshot-v1')));
        if ($signingKeyId === '' || strlen($signingKeyId) > 120) {
            $errors['signingKeyId'] = 'Enter a signing key reference id of 120 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $resourceCounts = [
            'clusters' => count(array_filter($this->repo->clusters(), static fn ($row): bool => $row->siteId === $site->id)),
            'hosts' => count(array_filter($this->repo->hosts(), static fn ($row): bool => $row->siteId === $site->id)),
            'hostConfigs' => count(array_filter($this->repo->hostConfigs(), static fn ($row): bool => $row->siteId === $site->id)),
            'storageClusters' => count(array_filter($this->repo->storageClusters(), static fn ($row): bool => $row->siteId === $site->id)),
            'networks' => count(array_filter($this->repo->networks(), static fn ($row): bool => $row->siteId === $site->id)),
            'siteCells' => count(array_filter($this->repo->siteCells(), static fn ($row): bool => $row->siteId === $site->id && $row->status !== 'revoked')),
        ];
        $manifest = [
            'siteId' => $site->id,
            'generation' => $generation,
            'issuedAt' => $issuedAt,
            'siteStatus' => $site->status,
            'desiredGeneration' => $site->desiredGeneration,
            'observedGeneration' => $site->observedGeneration,
            'resourceCounts' => $resourceCounts,
            'metadata' => $metadata,
        ];
        if (strlen(SkywriterProviderContract::canonicalJson($manifest)) > max(1024, min(65536, (int) ($this->settings()['maxManifestBytes'] ?? 16384)))) {
            throw HttpException::validation(['metadata' => 'Snapshot manifest is too large.']);
        }
        $digest = SkywriterProviderContract::snapshotDigest($manifest);
        $simulate = trim((string) ($input['simulate'] ?? ''));
        $providerResult = $this->skywriter->providerClient($ctx)->getDesiredSnapshot([
            'siteId' => $site->id,
            'generation' => $generation,
            'manifest' => $manifest,
            'resourceCounts' => $resourceCounts,
            'issuedAt' => $issuedAt,
            'validUntil' => $validUntil,
            'signingKeyId' => $signingKeyId,
            'signingAlgorithm' => $signingAlgorithm,
            'simulate' => $simulate,
        ]);
        if (isset($providerResult['error']) && trim((string) $providerResult['error']) !== '') {
            throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider could not sign the desired snapshot.');
        }
        $providedDigest = trim((string) ($providerResult['digest'] ?? ''));
        if ($providedDigest === '' || !hash_equals($digest, $providedDigest)) {
            throw HttpException::conflict('The provider snapshot digest does not match the canonical manifest digest.', 'snapshot_digest_mismatch', ['expectedDigest' => $digest, 'receivedDigest' => $providedDigest]);
        }
        if ((int) ($providerResult['generation'] ?? 0) !== $generation) {
            throw HttpException::conflict('The provider snapshot generation does not match the requested generation.', 'snapshot_stale', ['expectedGeneration' => $generation, 'receivedGeneration' => (int) ($providerResult['generation'] ?? 0)]);
        }
        if (isset($providerResult['siteId']) && trim((string) $providerResult['siteId']) !== '' && trim((string) $providerResult['siteId']) !== $site->id) {
            throw HttpException::conflict('The provider snapshot is bound to a different site.', 'snapshot_site_mismatch', ['expectedSiteId' => $site->id, 'receivedSiteId' => (string) $providerResult['siteId']]);
        }
        $algorithm = trim((string) ($providerResult['signatureAlgorithm'] ?? $signingAlgorithm));
        if (!in_array($algorithm, $this->configIds('siteCellSnapshotAlgorithms'), true)) {
            throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider returned an unsupported snapshot signing algorithm.');
        }
        $keyRef = trim((string) ($providerResult['signingKeyRef'] ?? ''));
        $keyId = trim((string) ($providerResult['signingKeyId'] ?? ''));
        $signature = trim((string) ($providerResult['signature'] ?? ''));
        if ($keyRef === '' || $keyId === '' || $signature === '' || strlen($keyRef) > 200 || strlen($keyId) > 120 || strlen($signature) > 256) {
            throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider returned incomplete snapshot signature metadata.');
        }
        $now = Dates::now();
        $snapshot = new SkywriterSiteSnapshotDTO(
            id: Ids::new('swssnap'),
            siteId: $site->id,
            generation: $generation,
            digest: $digest,
            manifest: $manifest,
            resourceCounts: $resourceCounts,
            signingKeyRef: $keyRef,
            signingKeyId: $keyId,
            signingAlgorithm: $algorithm,
            signature: $signature,
            issuedAt: $issuedAt,
            validUntil: $validUntil,
            status: 'active',
            metadata: $metadata,
            createdBy: $ctx->actorId() ?? '',
            createdAt: $now,
            updatedAt: $now,
        );
        $maxPerSite = max(1, min(500, (int) ($this->settings()['maxSnapshotsPerSite'] ?? 50)));
        foreach ($existing as $row) {
            if ($row->status === 'active') {
                $row->status = 'superseded';
                $row->updatedAt = $now;
                $this->repo->saveSiteSnapshot($row, $maxPerSite);
                $this->publish($ctx, 'site.snapshot_superseded', $this->snapshotEventPayload($row) + ['supersededBySnapshotId' => $snapshot->id], 'site-snapshot-superseded-' . $row->id . '-' . $snapshot->id);
            }
        }
        $this->repo->saveSiteSnapshot($snapshot, $maxPerSite);
        $this->publish($ctx, 'site.snapshot_generated', $this->snapshotEventPayload($snapshot), 'site-snapshot-generated-' . $snapshot->id);
        return $this->snapshotView($ctx, $snapshot);
    }

    /** @return array<string, mixed> */
    public function verifySiteSnapshot(AuthContextDTO $ctx, string $siteId, string $snapshotId, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $site = $this->findSiteOrFail($siteId);
        $this->assertCan($ctx, 'skywriter_site_snapshot', 'verify', $snapshotId, $site->id);
        $this->assertNoSecretInput($input);
        $snapshot = $this->findSnapshotForSiteOrFail($site->id, $snapshotId);
        $validated = $this->validateSnapshotMetadata($ctx, $snapshot, true, $input);
        $view = $this->snapshotView($ctx, $snapshot);
        return [
            'verified' => true,
            'snapshotId' => $snapshot->id,
            'siteId' => $site->id,
            'generation' => $snapshot->generation,
            'computedDigest' => $validated['digest'],
            'signatureAlgorithm' => $validated['signingAlgorithm'],
            'signatureValid' => true,
            'expiresInSeconds' => max(0, (int) strtotime($validated['validUntil']) - time()),
            'snapshot' => $view,
        ];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed>|null */
    public function applyProviderHeartbeat(AuthContextDTO $ctx, array $payload): ?array
    {
        $siteId = trim((string) ($payload['siteId'] ?? ''));
        $cellId = trim((string) ($payload['cellId'] ?? ''));
        $cell = null;
        if ($cellId !== '') {
            $cell = $this->repo->findSiteCell($cellId);
            if ($cell === null || ($siteId !== '' && $cell->siteId !== $siteId)) {
                return null;
            }
        } elseif ($siteId !== '') {
            foreach ($this->repo->siteCells() as $candidate) {
                if ($candidate->siteId === $siteId && $candidate->status !== 'revoked') {
                    $cell = $candidate;
                    if ($candidate->role === 'primary') {
                        break;
                    }
                }
            }
        }
        if ($cell === null || $cell->status === 'pending' || $cell->status === 'revoked') {
            return null;
        }
        $rawStatus = strtolower(trim((string) ($payload['status'] ?? 'ok')));
        $status = match ($rawStatus) {
            'ok', 'online', 'healthy' => 'online',
            'degraded', 'warning' => 'degraded',
            'offline', 'unreachable' => 'offline',
            default => throw HttpException::validation(['status' => 'Select a valid site-cell heartbeat status.']),
        };
        $details = is_array($payload['details'] ?? null) ? $payload['details'] : [];
        $input = array_merge($details, [
            'status' => $status,
            'observedAt' => trim((string) ($payload['observedAt'] ?? Dates::now())),
        ]);
        if (array_key_exists('lastLocalReconcileAt', $payload)) {
            $input['lastLocalReconcileAt'] = $payload['lastLocalReconcileAt'];
        }
        if (array_key_exists('bufferedEvents', $payload)) {
            $input['bufferedEvents'] = $payload['bufferedEvents'];
        }
        if (array_key_exists('lastRelayStatus', $payload)) {
            $input['lastRelayStatus'] = $payload['lastRelayStatus'];
        }
        if (array_key_exists('relayLagSeconds', $payload)) {
            $input['relayLagSeconds'] = $payload['relayLagSeconds'];
        }
        if (array_key_exists('lastError', $payload)) {
            $input['lastError'] = $payload['lastError'];
        }
        if (array_key_exists('error', $payload)) {
            $input['lastError'] = (string) $payload['error'];
        }
        $view = $this->recordHeartbeat($ctx, $cell, $input, true);
        return [
            'cellId' => $view['id'] ?? $cell->id,
            'siteId' => $cell->siteId,
            'status' => $view['status'] ?? $cell->status,
            'autonomyActive' => (bool) ($view['autonomy']['autonomyActive'] ?? $view['autonomyActive'] ?? false),
        ];
    }

    /** @return array<string, mixed> */
    private function recordHeartbeat(AuthContextDTO $ctx, SkywriterSiteCellDTO $cell, array $input, bool $fromProvider): array
    {
        $this->assertSiteNotFenced($cell->siteId);
        if ($cell->status === 'revoked') {
            throw HttpException::conflict('Revoked Skywriter site cells cannot send heartbeats.', 'site_cell_revoked', ['cellId' => $cell->id]);
        }
        if ($cell->status === 'pending') {
            throw HttpException::conflict('Enroll this Skywriter site cell before sending heartbeats.', 'site_cell_not_enrolled', ['cellId' => $cell->id]);
        }
        $rawStatus = strtolower(trim((string) ($input['status'] ?? 'online')));
        $status = match ($rawStatus) {
            'ok', 'online', 'healthy' => 'online',
            'degraded', 'warning' => 'degraded',
            'offline', 'unreachable' => 'offline',
            default => throw HttpException::validation(['status' => 'Select a valid site-cell heartbeat status.']),
        };
        $errors = [];
        $observedAt = array_key_exists('observedAt', $input) && trim((string) $input['observedAt']) !== ''
            ? $this->normalizeTimestamp((string) $input['observedAt'], 'observedAt', $errors)
            : Dates::now();
        if (isset($errors['observedAt'])) {
            throw HttpException::validation($errors);
        }
        $futureSkew = max(0, min(3600, (int) ($this->settings()['heartbeatFutureSkewSeconds'] ?? 300)));
        if (strtotime($observedAt) > time() + $futureSkew) {
            throw HttpException::validation(['observedAt' => 'Heartbeat timestamp is too far in the future.']);
        }
        if ($cell->lastHeartbeatAt !== null && $cell->lastHeartbeatAt !== '' && strtotime($observedAt) <= strtotime($cell->lastHeartbeatAt)) {
            throw HttpException::conflict('The site-cell heartbeat is stale or replayed.', 'stale_heartbeat', [
                'cellId' => $cell->id, 'lastHeartbeatAt' => $cell->lastHeartbeatAt, 'observedAt' => $observedAt,
            ]);
        }
        $this->assertTransition($cell->status, $status);
        $lastReconcile = null;
        if (array_key_exists('lastLocalReconcileAt', $input) && $input['lastLocalReconcileAt'] !== null && $input['lastLocalReconcileAt'] !== '') {
            $lastReconcile = $this->normalizeTimestamp((string) $input['lastLocalReconcileAt'], 'lastLocalReconcileAt', $errors);
            if (isset($errors['lastLocalReconcileAt'])) {
                throw HttpException::validation($errors);
            }
            if (strtotime($lastReconcile) > strtotime($observedAt) + 60) {
                throw HttpException::validation(['lastLocalReconcileAt' => 'Last local reconcile cannot be after the heartbeat timestamp.']);
            }
        }
        $buffered = $cell->bufferedEvents;
        if (array_key_exists('bufferedEvents', $input) && $input['bufferedEvents'] !== null && $input['bufferedEvents'] !== '') {
            if (!is_numeric($input['bufferedEvents']) || (int) $input['bufferedEvents'] < 0 || (int) $input['bufferedEvents'] > 100000) {
                throw HttpException::validation(['bufferedEvents' => 'Buffered events must be between 0 and 100000.']);
            }
            $buffered = (int) $input['bufferedEvents'];
        }
        $relayStatus = $cell->lastRelayStatus;
        if (array_key_exists('lastRelayStatus', $input) && $input['lastRelayStatus'] !== null) {
            if (!is_scalar($input['lastRelayStatus'])) {
                throw HttpException::validation(['lastRelayStatus' => 'Last relay status must be a short text summary.']);
            }
            $relayStatus = trim((string) $input['lastRelayStatus']);
            if (strlen($relayStatus) > 160 || preg_match('/[\x00-\x1F\x7F]/', $relayStatus) === 1) {
                throw HttpException::validation(['lastRelayStatus' => 'Last relay status must be 160 safe characters or fewer.']);
            }
        }
        $relayLag = $cell->relayLagSeconds;
        if (array_key_exists('relayLagSeconds', $input) && $input['relayLagSeconds'] !== null && $input['relayLagSeconds'] !== '') {
            if (!is_numeric($input['relayLagSeconds']) || (int) $input['relayLagSeconds'] < 0 || (int) $input['relayLagSeconds'] > 86400) {
                throw HttpException::validation(['relayLagSeconds' => 'Relay lag must be between 0 and 86400 seconds.']);
            }
            $relayLag = (int) $input['relayLagSeconds'];
        }
        $error = $cell->lastError;
        if (array_key_exists('lastError', $input) && $input['lastError'] !== null) {
            $error = trim((string) $input['lastError']) !== '' ? $this->safeError((string) $input['lastError']) : null;
        }
        if ($status === 'online' && $error !== null && (!array_key_exists('lastError', $input) || trim((string) $input['lastError']) === '')) {
            $error = null;
        }
        $beforeAutonomy = $this->autonomyProjection($cell)['autonomyActive'];
        $previousStatus = $cell->status;
        $now = Dates::now();
        $cell->status = $status;
        $cell->lastHeartbeatAt = $observedAt;
        if ($lastReconcile !== null) {
            $cell->lastLocalReconcileAt = $lastReconcile;
        }
        $cell->bufferedEvents = $buffered;
        $cell->lastRelayStatus = $relayStatus;
        $cell->relayLagSeconds = $relayLag;
        $cell->lastError = $error;
        $cell->updatedBy = $ctx->actorId() ?? '';
        $cell->updatedAt = $now;
        $afterAutonomy = $this->autonomyProjection($cell)['autonomyActive'];
        $this->repo->saveSiteCell($cell);
        $payload = $this->cellEventPayload($cell) + [
            'observedAt' => $observedAt,
            'lastLocalReconcileAt' => $cell->lastLocalReconcileAt,
            'bufferedEvents' => $cell->bufferedEvents,
            'lastRelayStatus' => $cell->lastRelayStatus,
            'relayLagSeconds' => $cell->relayLagSeconds,
            'autonomyActive' => $afterAutonomy,
            'fromProvider' => $fromProvider,
        ];
        $this->publish($ctx, 'site_cell.heartbeat', $payload, 'site-cell-heartbeat-' . $cell->id . '-' . $observedAt);
        if ($previousStatus !== $status) {
            $this->publish($ctx, 'site_cell.status_changed', $payload + ['previousStatus' => $previousStatus, 'status' => $status], 'site-cell-status-' . $cell->id . '-' . $previousStatus . '-' . $status . '-' . $observedAt);
        }
        if ($beforeAutonomy !== $afterAutonomy) {
            $this->publish($ctx, 'site_cell.autonomy_changed', $payload + ['autonomyActive' => $afterAutonomy, 'previousAutonomyActive' => $beforeAutonomy], 'site-cell-autonomy-' . $cell->id . '-' . ($afterAutonomy ? 'on' : 'off') . '-' . $observedAt);
        }
        return $this->cellView($ctx, $cell);
    }

    /** @param array<string, string> $errors @return array<string, mixed> */
    private function normalizeCellFields(AuthContextDTO $ctx, array $input, ?SkywriterSiteCellDTO $existing, ?SkywriterSiteDTO $site, array &$errors): array
    {
        $siteId = $existing?->siteId ?? trim((string) ($input['siteId'] ?? ''));
        $defaultName = $site !== null ? $site->name . ' site cell' : 'Site cell';
        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : ($existing?->name ?? $defaultName);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Display name must be between 2 and 120 characters.';
        }
        $role = array_key_exists('role', $input) ? trim((string) $input['role']) : ($existing?->role ?? 'primary');
        if (!in_array($role, $this->configIds('siteCellRoles'), true)) {
            $errors['role'] = 'Select a valid site-cell role.';
        }
        $agentVersion = array_key_exists('agentVersion', $input) ? trim((string) $input['agentVersion']) : ($existing?->agentVersion ?? '');
        if ($agentVersion !== '' && (mb_strlen($agentVersion) > 60 || preg_match('/[\x00-\x1F\x7F]/', $agentVersion) === 1)) {
            $errors['agentVersion'] = 'Agent version must be 60 safe characters or fewer.';
        }
        $apiVersion = array_key_exists('apiVersion', $input) && trim((string) $input['apiVersion']) !== '' ? trim((string) $input['apiVersion']) : ($existing?->apiVersion ?? SkywriterProviderContract::API_VERSION);
        if (mb_strlen($apiVersion) > 30 || preg_match('/^[A-Za-z0-9._-]+$/', $apiVersion) !== 1) {
            $errors['apiVersion'] = 'API version must be 30 safe characters or fewer.';
        }
        $protocol = array_key_exists('protocol', $input) ? trim((string) $input['protocol']) : ($existing?->protocol ?? ($this->settings()['defaultProtocol'] ?? 'https_mtls'));
        if (!in_array($protocol, $this->configIds('siteCellProtocols'), true)) {
            $errors['protocol'] = 'Select a valid site-cell protocol.';
        }
        $autonomyMode = array_key_exists('autonomyMode', $input) ? trim((string) $input['autonomyMode']) : ($existing?->autonomyMode ?? ($this->settings()['defaultAutonomyMode'] ?? 'full'));
        if (!in_array($autonomyMode, $this->configIds('siteCellAutonomyModes'), true)) {
            $errors['autonomyMode'] = 'Select a valid autonomy mode.';
        }
        $minOffline = max(1, (int) ($this->settings()['minOfflineSeconds'] ?? 30));
        $maxOffline = max($minOffline, (int) ($this->settings()['maxOfflineSeconds'] ?? 2592000));
        $defaultOffline = max($minOffline, min($maxOffline, (int) ($this->settings()['defaultOfflineSeconds'] ?? 900)));
        $maxOfflineSeconds = array_key_exists('maxOfflineSeconds', $input) && $input['maxOfflineSeconds'] !== '' && $input['maxOfflineSeconds'] !== null
            ? (int) $input['maxOfflineSeconds']
            : ($existing?->maxOfflineSeconds ?? $defaultOffline);
        if ($maxOfflineSeconds < $minOffline || $maxOfflineSeconds > $maxOffline) {
            $errors['maxOfflineSeconds'] = 'Maximum offline autonomy window must be between ' . $minOffline . ' and ' . $maxOffline . ' seconds.';
        }
        $upstream = array_key_exists('upstreamCellId', $input) ? trim((string) ($input['upstreamCellId'] ?? '')) : ($existing?->upstreamCellId ?? '');
        if ($role === 'relay' && $upstream === '') {
            $errors['upstreamCellId'] = 'Relay site cells require an upstream site cell.';
        }
        if ($upstream !== '' && $existing !== null && $upstream === $existing->id) {
            $errors['upstreamCellId'] = 'A site cell cannot use itself as upstream.';
        }
        $targetsRaw = array_key_exists('snapshotTargets', $input) ? $input['snapshotTargets'] : ($existing?->snapshotTargets ?? []);
        $targets = $this->normalizeStringList($targetsRaw, 'snapshotTargets', $errors);
        $maxTargets = max(1, min(100, (int) ($this->settings()['maxSnapshotTargets'] ?? 20)));
        if (count($targets) > $maxTargets) {
            $errors['snapshotTargets'] = 'At most ' . $maxTargets . ' snapshot distribution targets are allowed.';
        }
        $scopesRaw = array_key_exists('allowedSharedScopes', $input) ? $input['allowedSharedScopes'] : ($existing?->allowedSharedScopes ?? []);
        $scopes = $this->normalizeStringList($scopesRaw, 'allowedSharedScopes', $errors);
        $allowedScopes = $this->configIds('siteCellSharedScopes');
        foreach ($scopes as $scope) {
            if (!in_array($scope, $allowedScopes, true)) {
                $errors['allowedSharedScopes'] = 'Select valid shared resource scopes.';
                break;
            }
        }
        $capsRaw = array_key_exists('capabilities', $input) ? $input['capabilities'] : ($existing?->capabilities ?? []);
        $caps = $this->normalizeStringList($capsRaw, 'capabilities', $errors);
        $maxCaps = max(1, min(64, (int) ($this->settings()['maxCapabilities'] ?? 32)));
        if (count($caps) > $maxCaps) {
            $errors['capabilities'] = 'At most ' . $maxCaps . ' provider capabilities may be advertised.';
        }
        foreach ($caps as $cap) {
            if (!in_array($cap, SkywriterProviderContract::FEATURES, true)) {
                $errors['capabilities'] = 'Select valid provider contract capabilities.';
                break;
            }
        }
        $secretIdsRaw = array_key_exists('secretRefIds', $input) ? $input['secretRefIds'] : ($existing?->secretRefIds ?? []);
        $secretIds = $this->normalizeStringList($secretIdsRaw, 'secretRefIds', $errors);
        $maxSecrets = max(1, min(100, (int) ($this->settings()['maxSecretRefs'] ?? 20)));
        if (count($secretIds) > $maxSecrets) {
            $errors['secretRefIds'] = 'At most ' . $maxSecrets . ' secret reference identifiers are allowed.';
        }
        foreach ($secretIds as $secretId) {
            if (strlen($secretId) > 120 || $this->repo->findSecretRef($ctx->tenant->id, $secretId) === null) {
                $errors['secretRefIds'] = 'Choose existing Skywriter secret-reference identifiers.';
                break;
            }
        }
        return [
            'siteId' => $siteId,
            'name' => $name,
            'role' => $role,
            'agentVersion' => $agentVersion,
            'apiVersion' => $apiVersion,
            'apiContractVersion' => $existing?->apiContractVersion ?: SkywriterProviderContract::PROVIDER_API_VERSION,
            'protocol' => $protocol,
            'autonomyMode' => $autonomyMode,
            'maxOfflineSeconds' => $maxOfflineSeconds,
            'upstreamCellId' => $upstream,
            'snapshotTargets' => $targets,
            'allowedSharedScopes' => $scopes,
            'capabilities' => $caps,
            'secretRefIds' => $secretIds,
        ];
    }

    /** @return string[] */
    private function normalizeStringList(mixed $raw, string $field, array &$errors): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $raw = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $value): bool => $value !== ''));
        }
        if (!is_array($raw)) {
            $errors[$field] = 'Provide a list of safe string values.';
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (!is_scalar($item)) {
                $errors[$field] = 'Provide a list of safe string values.';
                return [];
            }
            $text = trim((string) $item);
            if ($text === '') continue;
            if (strlen($text) > 160 || preg_match('/[\x00-\x1F\x7F]/', $text) === 1) {
                $errors[$field] = 'List entries must be 160 safe characters or fewer.';
                return [];
            }
            if (!in_array($text, $out, true)) {
                $out[] = $text;
            }
        }
        return $out;
    }

    private function assertTopology(AuthContextDTO $ctx, string $selfId, string $siteId, string $role, string $upstreamId, array $targets): void
    {
        $cells = [];
        foreach ($this->repo->siteCells() as $cell) {
            $cells[$cell->id] = $cell;
        }
        $maxHops = max(1, min(16, (int) ($this->settings()['maxRelayHops'] ?? 4)));
        $errors = [];
        $ancestors = [];
        if ($upstreamId !== '') {
            if ($selfId !== '' && $upstreamId === $selfId) {
                throw HttpException::conflict('The relay topology cannot contain a cycle.', 'relay_cycle', ['cellId' => $selfId]);
            }
            if (!isset($cells[$upstreamId])) {
                $errors['upstreamCellId'] = 'Choose an existing upstream site cell.';
            } elseif ($cells[$upstreamId]->status === 'revoked') {
                $errors['upstreamCellId'] = 'The upstream site cell is revoked.';
            } else {
                $chain = [];
                $seen = [];
                $currentId = $upstreamId;
                $hops = 0;
                while ($currentId !== '') {
                    if ($currentId === $selfId) {
                        throw HttpException::conflict('The relay topology cannot contain a cycle.', 'relay_cycle', ['cellId' => $selfId]);
                    }
                    if (isset($seen[$currentId])) {
                        throw HttpException::conflict('The relay topology cannot contain a cycle.', 'relay_cycle', ['cellId' => $currentId]);
                    }
                    if (!isset($cells[$currentId])) {
                        break;
                    }
                    $seen[$currentId] = true;
                    $chain[] = $currentId;
                    $hops++;
                    if ($hops > $maxHops) {
                        throw HttpException::conflict('The relay topology exceeds the maximum hop limit.', 'relay_hop_limit', ['maxRelayHops' => $maxHops]);
                    }
                    $currentId = $cells[$currentId]->upstreamCellId;
                }
                $ancestors = $seen;
            }
        }
        if ($selfId === '' && $role === 'relay' && $upstreamId === '') {
            $errors['upstreamCellId'] = 'Relay site cells require an upstream site cell.';
        }
        foreach ($targets as $targetId) {
            if ($selfId !== '' && $targetId === $selfId) {
                throw HttpException::conflict('A site cell cannot distribute snapshots to itself.', 'relay_cycle', ['cellId' => $selfId]);
            }
            if (!isset($cells[$targetId])) {
                $errors['snapshotTargets'] = 'Choose existing site cells as snapshot distribution targets.';
            } elseif ($cells[$targetId]->status === 'revoked') {
                $errors['snapshotTargets'] = 'Revoked site cells cannot be snapshot distribution targets.';
            } elseif (isset($ancestors[$targetId])) {
                throw HttpException::conflict('Snapshot distribution cannot loop back to an upstream cell.', 'relay_cycle', ['cellId' => $selfId, 'targetCellId' => $targetId]);
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        // Snapshot distribution targets must stay acyclic even when cells have no upstream edge.
        if ($selfId !== '' && $targets !== []) {
            $targetGraph = [];
            foreach ($cells as $cellId => $row) {
                $targetGraph[$cellId] = $row->snapshotTargets;
            }
            $targetGraph[$selfId] = $targets;
            $stack = $targets;
            $seenTargets = [];
            while ($stack !== []) {
                $currentId = array_pop($stack);
                if ($currentId === '') {
                    continue;
                }
                if ($currentId === $selfId) {
                    throw HttpException::conflict('Snapshot distribution targets cannot form a relay cycle.', 'relay_cycle', ['cellId' => $selfId]);
                }
                if (isset($seenTargets[$currentId])) {
                    continue;
                }
                $seenTargets[$currentId] = true;
                foreach (($targetGraph[$currentId] ?? []) as $nextId) {
                    $stack[] = $nextId;
                }
            }
        }
    }

    /** @param array<string, mixed> $override @return array{digest:string,validUntil:string,issuedAt:string,signingAlgorithm:string} */
    private function validateSnapshotMetadata(AuthContextDTO $ctx, SkywriterSiteSnapshotDTO $snapshot, bool $requireFresh, array $override = []): array
    {
        $allowedOverride = ['siteId', 'generation', 'digest', 'manifest', 'issuedAt', 'validUntil', 'signingAlgorithm', 'signature', 'signingKeyId', 'resourceCounts'];
        $data = $snapshot->toArray();
        foreach ($allowedOverride as $field) {
            if (array_key_exists($field, $override)) {
                $data[$field] = $override[$field];
            }
        }
        $siteId = trim((string) ($data['siteId'] ?? ''));
        if ($siteId !== $snapshot->siteId) {
            throw HttpException::conflict('The snapshot is bound to a different Skywriter site.', 'snapshot_site_mismatch', ['expectedSiteId' => $snapshot->siteId, 'receivedSiteId' => $siteId]);
        }
        $generation = max(0, (int) ($data['generation'] ?? 0));
        if ($generation < 1) {
            throw HttpException::validation(['generation' => 'Snapshot generation must be a positive whole number.']);
        }
        $manifest = is_array($data['manifest'] ?? null) ? $data['manifest'] : null;
        if ($manifest === null || strlen(SkywriterProviderContract::canonicalJson($manifest)) > max(1024, min(65536, (int) ($this->settings()['maxManifestBytes'] ?? 16384)))) {
            throw HttpException::validation(['manifest' => 'Snapshot manifest is missing or too large.']);
        }
        $digest = SkywriterProviderContract::snapshotDigest($manifest);
        $receivedDigest = trim((string) ($data['digest'] ?? ''));
        if ($receivedDigest === '' || !hash_equals($digest, $receivedDigest)) {
            throw HttpException::conflict('The snapshot digest does not match its canonical manifest.', 'snapshot_digest_mismatch', ['expectedDigest' => $digest, 'receivedDigest' => $receivedDigest]);
        }
        $errors = [];
        $issuedAt = $this->normalizeTimestamp((string) ($data['issuedAt'] ?? ''), 'issuedAt', $errors);
        $validUntil = $this->normalizeTimestamp((string) ($data['validUntil'] ?? ''), 'validUntil', $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (strtotime($validUntil) <= strtotime($issuedAt)) {
            throw HttpException::validation(['validUntil' => 'Snapshot valid-until must be after issued-at.']);
        }
        $algorithm = trim((string) ($data['signingAlgorithm'] ?? ''));
        if (!in_array($algorithm, $this->configIds('siteCellSnapshotAlgorithms'), true)) {
            throw HttpException::validation(['signingAlgorithm' => 'Select a valid snapshot signing algorithm.']);
        }
        $signature = trim((string) ($data['signature'] ?? ''));
        $keyId = trim((string) ($data['signingKeyId'] ?? ''));
        if ($signature === '' || $keyId === '') {
            throw HttpException::conflict('The snapshot signature metadata is incomplete.', 'snapshot_signature_invalid', ['snapshotId' => $snapshot->id]);
        }
        $now = time();
        if (strtotime($validUntil) <= $now) {
            throw HttpException::conflict('The Skywriter site snapshot has expired.', 'snapshot_expired', ['snapshotId' => $snapshot->id, 'validUntil' => $validUntil]);
        }
        if ($algorithm === 'mock-sha256') {
            $expectedSignature = hash('sha256', 'local-mock-site-snapshot|' . $keyId . '|' . $digest . '|' . $issuedAt . '|' . $validUntil);
            if (!hash_equals($expectedSignature, $signature)) {
                throw HttpException::conflict('The snapshot mock signature does not match its signed metadata.', 'snapshot_signature_invalid', ['snapshotId' => $snapshot->id]);
            }
        }
        if ($requireFresh) {
            $maxGeneration = 0;
            foreach ($this->repo->siteSnapshots($snapshot->siteId) as $row) {
                $maxGeneration = max($maxGeneration, $row->generation);
            }
            if ($snapshot->status !== 'active') {
                throw HttpException::conflict('Only active Skywriter site snapshots are accepted.', 'snapshot_stale', ['snapshotId' => $snapshot->id, 'status' => $snapshot->status]);
            }
            if ($generation < $maxGeneration) {
                throw HttpException::conflict('The Skywriter site snapshot is older than the current site generation.', 'snapshot_stale', ['latestGeneration' => $maxGeneration, 'receivedGeneration' => $generation]);
            }
        }
        return [
            'digest' => $digest,
            'validUntil' => $validUntil,
            'issuedAt' => $issuedAt,
            'signingAlgorithm' => $algorithm,
        ];
    }

    private function findSnapshotForSiteOrFail(string $siteId, string $snapshotId): SkywriterSiteSnapshotDTO
    {
        $snapshot = $this->repo->findSiteSnapshotForSite($siteId, trim($snapshotId));
        if ($snapshot === null) {
            throw HttpException::notFound('Skywriter site snapshot not found.', 'skywriter_site_snapshot_not_found');
        }
        return $snapshot;
    }

    private function assertSiteStillExists(string $siteId): void
    {
        if ($this->repo->findSite($siteId) === null) {
            throw HttpException::validation(['siteId' => 'Choose an existing Skywriter site.']);
        }
    }

    private function assertSiteNotFenced(string $siteId): void
    {
        $site = $this->repo->findSite($siteId);
        if ($site !== null && $site->fenced) {
            throw HttpException::conflict('The Skywriter site is fenced; site-cell operations and heartbeats are rejected.', 'site_fenced', [
                'siteId' => $site->id, 'fencingEpoch' => $site->fencingEpoch, 'fencingReason' => $site->fencingReason,
            ]);
        }
    }

    private function assertTransition(string $from, string $to): void
    {
        if ($from === $to) return;
        $transitions = $this->config()['siteCellTransitions'] ?? [];
        $allowed = is_array($transitions[$from] ?? null) ? $transitions[$from] : [];
        if (!in_array($to, $allowed, true)) {
            throw HttpException::conflict('Invalid Skywriter site-cell status transition.', 'invalid_site_cell_transition', ['from' => $from, 'to' => $to]);
        }
    }

    /** @param array<string, string> $errors */
    private function normalizeTimestamp(string $value, string $field, array &$errors): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 60 || strtotime($value) === false) {
            $errors[$field] = 'Enter a valid ISO date/time.';
            return Dates::now();
        }
        return Dates::normalize($value);
    }

    /** @return array<string, mixed> */
    private function autonomyProjection(SkywriterSiteCellDTO $cell, ?int $now = null): array
    {
        $now = $now ?? time();
        $offlineSeconds = null;
        if ($cell->lastHeartbeatAt !== null && $cell->lastHeartbeatAt !== '') {
            $offlineSeconds = max(0, $now - (int) strtotime($cell->lastHeartbeatAt));
        }
        $heartbeatStale = $offlineSeconds === null || $offlineSeconds > $cell->maxOfflineSeconds;
        $snapshotExpired = false;
        $snapshotState = 'missing';
        if ($cell->lastSnapshotId !== '') {
            $snapshotState = 'active';
            if ($cell->lastSnapshotValidUntil !== null && $cell->lastSnapshotValidUntil !== '' && (int) strtotime($cell->lastSnapshotValidUntil) <= $now) {
                $snapshotExpired = true;
                $snapshotState = 'expired';
            }
        }
        $isOffline = $cell->status === 'offline' || $heartbeatStale;
        $blockedReason = '';
        if ($cell->status === 'revoked') {
            $blockedReason = 'revoked';
        } elseif ($cell->status === 'pending') {
            $blockedReason = 'not_enrolled';
        } elseif ($cell->lastSnapshotId === '') {
            $blockedReason = 'no_snapshot';
        } elseif ($snapshotExpired) {
            $blockedReason = 'snapshot_expired';
        } elseif ($cell->autonomyMode === 'observe') {
            $blockedReason = 'observe_mode';
        } elseif (!$isOffline) {
            $blockedReason = 'online_no_autonomy';
        }
        $autonomyActive = $blockedReason === '' && in_array($cell->status, ['enrolled', 'online', 'degraded', 'offline'], true);
        return [
            'offlineSeconds' => $offlineSeconds,
            'heartbeatStale' => $heartbeatStale,
            'autonomyActive' => $autonomyActive,
            'autonomyBlockedReason' => $blockedReason,
            'snapshotExpired' => $snapshotExpired,
            'snapshotState' => $snapshotState,
            'canReconcileLocally' => in_array($cell->autonomyMode, ['full', 'limited'], true) && $cell->lastSnapshotId !== '' && !$snapshotExpired && $cell->status !== 'revoked',
        ];
    }

    /** @return array<string, mixed> */
    private function cellView(AuthContextDTO $ctx, SkywriterSiteCellDTO $cell): array
    {
        $raw = $cell->toArray();
        $site = $this->repo->findSite($cell->siteId);
        $raw['siteName'] = $site?->name ?? '';
        $raw['roleLabel'] = $this->labelFor('siteCellRoles', $cell->role);
        $raw['statusLabel'] = $this->labelFor('siteCellStates', $cell->status);
        $raw['protocolLabel'] = $this->labelFor('siteCellProtocols', $cell->protocol);
        $raw['autonomyModeLabel'] = $this->labelFor('siteCellAutonomyModes', $cell->autonomyMode);
        $raw['capabilityLabels'] = array_map(fn (string $cap): string => $this->labelFor('providerFeatures', $cap), $cell->capabilities);
        $raw['scopeLabels'] = array_map(fn (string $scope): string => $this->labelFor('siteCellSharedScopes', $scope), $cell->allowedSharedScopes);
        $projection = $this->autonomyProjection($cell);
        $raw['autonomy'] = $projection;
        $raw['autonomyActive'] = $projection['autonomyActive'];
        $raw['autonomyBlockedReason'] = $projection['autonomyBlockedReason'];
        $raw['offlineSeconds'] = $projection['offlineSeconds'];
        $raw['heartbeatStale'] = $projection['heartbeatStale'];
        $raw['snapshotExpired'] = $projection['snapshotExpired'];
        $cells = [];
        foreach ($this->repo->siteCells() as $row) {
            $cells[$row->id] = $row;
        }
        $chain = [];
        $seen = [];
        $current = $cell->id;
        while ($current !== '' && isset($cells[$current]) && !isset($seen[$current])) {
            $seen[$current] = true;
            $chain[] = $current;
            $current = $cells[$current]->upstreamCellId;
        }
        $raw['relayPath'] = array_reverse($chain);
        $raw['relayHops'] = max(0, count($chain) - 1);
        $raw['downstreamCellIds'] = array_values(array_map(
            static fn (SkywriterSiteCellDTO $row): string => $row->id,
            array_filter($cells, static fn (SkywriterSiteCellDTO $row): bool => $row->upstreamCellId === $cell->id)
        ));
        $lastSnapshot = $cell->lastSnapshotId !== '' ? $this->repo->findSiteSnapshotForSite($cell->siteId, $cell->lastSnapshotId) : null;
        $raw['lastSnapshot'] = $lastSnapshot !== null ? $this->snapshotView($ctx, $lastSnapshot) : null;
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_site_cell', SkywriterPolicies::siteCellObject($cell->toArray()));
        $raw['permissions'] = [
            'canManage' => (bool) ($raw['access']['manage'] ?? false),
        ];
        if (!SkywriterPolicies::siteMutable($ctx)) {
            $redacted = ['secretRefIds', 'createdBy', 'updatedBy'];
            foreach ($redacted as $field) {
                unset($raw[$field]);
            }
            $raw['redactedFields'] = $redacted;
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function snapshotView(AuthContextDTO $ctx, SkywriterSiteSnapshotDTO $snapshot): array
    {
        $raw = $snapshot->toArray();
        $site = $this->repo->findSite($snapshot->siteId);
        $now = time();
        $raw['siteName'] = $site?->name ?? '';
        $raw['statusLabel'] = ucfirst($snapshot->status);
        $raw['algorithmLabel'] = $this->labelFor('siteCellSnapshotAlgorithms', $snapshot->signingAlgorithm);
        $raw['expired'] = $snapshot->validUntil !== '' && (int) strtotime($snapshot->validUntil) <= $now;
        $raw['ageSeconds'] = $snapshot->issuedAt !== '' ? max(0, $now - (int) strtotime($snapshot->issuedAt)) : null;
        $raw['expiresInSeconds'] = $snapshot->validUntil !== '' ? max(0, (int) strtotime($snapshot->validUntil) - $now) : null;
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_site_snapshot', SkywriterPolicies::siteSnapshotObject($snapshot->toArray()));
        if (!SkywriterPolicies::siteMutable($ctx)) {
            $redacted = ['signingKeyRef', 'signingKeyId', 'signature', 'createdBy', 'updatedBy', 'metadata'];
            foreach ($redacted as $field) {
                unset($raw[$field]);
            }
            $raw['redactedFields'] = $redacted;
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function cellEventPayload(SkywriterSiteCellDTO $cell): array
    {
        return [
            'cellId' => $cell->id,
            'cellName' => $cell->name,
            'siteId' => $cell->siteId,
            'role' => $cell->role,
            'status' => $cell->status,
            'protocol' => $cell->protocol,
            'agentVersion' => $cell->agentVersion,
            'autonomyMode' => $cell->autonomyMode,
            'maxOfflineSeconds' => $cell->maxOfflineSeconds,
            'upstreamCellId' => $cell->upstreamCellId,
            'rotationSerial' => $cell->rotationSerial,
            'lastSnapshotId' => $cell->lastSnapshotId,
            'lastSnapshotGeneration' => $cell->lastSnapshotGeneration,
            'lastHeartbeatAt' => $cell->lastHeartbeatAt,
            'lastRelayStatus' => $cell->lastRelayStatus,
            'bufferedEvents' => $cell->bufferedEvents,
            'relayLagSeconds' => $cell->relayLagSeconds,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshotEventPayload(SkywriterSiteSnapshotDTO $snapshot): array
    {
        return [
            'snapshotId' => $snapshot->id,
            'siteId' => $snapshot->siteId,
            'generation' => $snapshot->generation,
            'digest' => $snapshot->digest,
            'status' => $snapshot->status,
            'signingAlgorithm' => $snapshot->signingAlgorithm,
            'signingKeyId' => $snapshot->signingKeyId,
            'issuedAt' => $snapshot->issuedAt,
            'validUntil' => $snapshot->validUntil,
            'resourceCounts' => $snapshot->resourceCounts,
        ];
    }

    /** @param array<string, mixed> $value */
    private function assertNoSecretInput(array $value, int $depth = 0, string $path = ''): void
    {
        if ($depth > 6) {
            return;
        }
        foreach ($value as $key => $entry) {
            $keyString = (string) $key;
            if (is_string($key) && $keyString !== 'secretRefIds' && preg_match('/pass(word|wd)?|secret|token|certificate|cert|private[_-]?key|credential|api[_-]?key|key[_-]?material|enrollment[_-]?key/i', $keyString) === 1) {
                throw HttpException::validation(['secretValue' => 'Secret, certificate, private-key and token values cannot be stored for Skywriter site cells.']);
            }
            if (is_array($entry)) {
                $this->assertNoSecretInput($entry, $depth + 1, $path . '.' . $keyString);
            } elseif (is_string($entry) && preg_match('/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----/', $entry) === 1) {
                throw HttpException::validation(['secretValue' => 'PEM private-key material cannot be stored for Skywriter site cells.']);
            }
        }
    }

    /** @return string[] */
    private function configIds(string $key): array
    {
        $out = [];
        foreach (($this->config()[$key] ?? []) as $row) {
            if (is_array($row) && is_scalar($row['id'] ?? null) && trim((string) $row['id']) !== '') {
                $out[] = trim((string) $row['id']);
            }
        }
        return $out;
    }

    private function labelFor(string $listKey, string $id): string
    {
        foreach (($this->config()[$listKey] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                return (string) ($row['label'] ?? $id);
            }
        }
        return ucfirst(str_replace('_', ' ', $id));
    }

    private function safeError(string $error): string
    {
        $error = trim(preg_replace('/\s+/', ' ', $error) ?? $error);
        return mb_strlen($error) > 500 ? mb_substr($error, 0, 500) : $error;
    }

    /** @param array<string, mixed> $payload */
    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
            // Projection failures must not roll back persisted platform site-cell state.
        }
    }
}
