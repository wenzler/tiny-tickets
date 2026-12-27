<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterControlPlaneDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\ItsmConfig;

/**
 * Platform-scoped Skywriter control-plane HA/failover/fencing projection.
 * Tiny Tickets stores and validates contract metadata only; PostgreSQL HA,
 * leader election, quorum and active fencing remain external to core.
 */
final class SkywriterControlPlaneService
{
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
        $raw = $this->config()['controlPlane'] ?? [];
        return is_array($raw) ? $raw : [];
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Skywriter control-plane metadata cannot be changed.', 'read_only');
        }
    }

    private function assertCan(AuthContextDTO $ctx, string $operation): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_control_plane', $operation, ['id' => 'control', 'scope' => 'platform'])) {
            throw HttpException::forbidden('Platform authority is required to ' . $operation . ' the Skywriter control plane.');
        }
    }

    /** @param array<string, mixed> $settings */
    public static function defaultRecord(array $settings = [], string $clusterId = 'skywriter-control'): SkywriterControlPlaneDTO
    {
        $haMode = (string) ($settings['haMode'] ?? 'single');
        if (!in_array($haMode, SkywriterControlPlaneDTO::HA_MODES, true)) {
            $haMode = 'single';
        }
        $clusterId = trim($clusterId) !== '' ? trim($clusterId) : 'skywriter-control';
        $epoch = 1;
        $now = Dates::now();
        return new SkywriterControlPlaneDTO(
            id: 'control',
            clusterId: $clusterId,
            haMode: $haMode,
            leaderNodeId: $clusterId . '-1',
            leaderEpoch: $epoch,
            fencingToken: SkywriterProviderContract::fencingTokenFor($epoch, $clusterId),
            leaderState: 'leader',
            quorumStatus: $haMode === 'leader_standby' ? 'healthy' : 'healthy',
            quorumSize: $haMode === 'leader_standby' ? 2 : 1,
            healthyNodes: $haMode === 'leader_standby' ? 2 : 1,
            nodes: $haMode === 'leader_standby'
                ? [
                    ['nodeId' => $clusterId . '-1', 'role' => 'api', 'status' => 'healthy', 'leader' => true, 'replicationLagSeconds' => 0, 'version' => '', 'compatibility' => 'unknown', 'lastHeartbeatAt' => $now],
                    ['nodeId' => $clusterId . '-2', 'role' => 'standby', 'status' => 'healthy', 'leader' => false, 'replicationLagSeconds' => 0, 'version' => '', 'compatibility' => 'unknown', 'lastHeartbeatAt' => $now],
                ]
                : [['nodeId' => $clusterId . '-1', 'role' => 'api', 'status' => 'healthy', 'leader' => true, 'replicationLagSeconds' => 0, 'version' => '', 'compatibility' => 'unknown', 'lastHeartbeatAt' => $now]],
            replicationLagSeconds: 0,
            readiness: 'ready',
            readinessMessage: 'Control-plane HA projection is initialized locally.',
            providerApiVersion: SkywriterProviderContract::PROVIDER_API_VERSION,
            version: '',
            compatibility: 'unknown',
            fencingState: 'unfenced',
            fenced: false,
            fencingReason: '',
            lastFailoverAt: null,
            lastLeaderChangeAt: null,
            lastHeartbeatAt: $now,
            details: ['projection' => 'local-default'],
            updatedBy: '',
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public static function writeBlockReason(?SkywriterControlPlaneDTO $controlPlane): string
    {
        if ($controlPlane === null) {
            return '';
        }
        if ($controlPlane->fenced || $controlPlane->fencingState === 'fenced' || $controlPlane->readiness === 'fenced') {
            return 'fenced';
        }
        if ($controlPlane->readiness === 'quorum_loss' || $controlPlane->quorumStatus === 'quorum_loss') {
            return 'quorum_loss';
        }
        if ($controlPlane->readiness === 'no_leader' || $controlPlane->leaderState === 'no_leader' || trim($controlPlane->leaderNodeId) === '') {
            return 'no_leader';
        }
        return '';
    }

    /** @return array<string, mixed> */
    public function status(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'read');
        $record = $this->repo->controlPlane();
        if ($record === null) {
            $record = self::defaultRecord($this->skywriter->settingsValues($ctx));
        }
        if (($input['refresh'] ?? false) === true || ($input['refresh'] ?? '') === '1') {
            return $this->refresh($ctx, $input);
        }
        return $this->view($ctx, $record);
    }

    /** @return array<string, mixed> */
    public function refresh(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCan($ctx, 'refresh');
        $settings = $this->skywriter->settingsValues($ctx);
        $existing = $this->repo->controlPlane() ?? self::defaultRecord($settings);
        $clusterId = trim((string) ($settings['clusterId'] ?? '')) ?: ($existing->clusterId ?: 'skywriter-control');
        $scope = [
            'clusterId' => $clusterId,
            'haMode' => (string) ($settings['haMode'] ?? $existing->haMode),
            'replicaStalenessSeconds' => max(1, (int) ($settings['readReplicaMaxLagSeconds'] ?? 60)),
        ];
        if (isset($input['simulate']) && is_scalar($input['simulate']) && trim((string) $input['simulate']) !== '') {
            $scope['simulate'] = trim((string) $input['simulate']);
        }
        $raw = $this->skywriter->providerClient($ctx)->controlPlaneStatus($scope);
        if (!is_array($raw) || !isset($raw['leaderEpoch'], $raw['fencingToken'])) {
            throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider returned invalid control-plane status metadata.');
        }
        $now = Dates::now();
        $normalized = SkywriterControlPlaneDTO::fromArray($raw + [
            'id' => 'control',
            'clusterId' => $clusterId,
            'haMode' => (string) ($settings['haMode'] ?? $existing->haMode),
            'createdAt' => $existing->createdAt !== '' ? $existing->createdAt : $now,
            'updatedAt' => $now,
            'updatedBy' => $ctx->actorId() ?? '',
            'lastFailoverAt' => $existing->lastFailoverAt,
            'lastLeaderChangeAt' => $existing->lastLeaderChangeAt,
        ]);
        $normalized->id = 'control';
        $normalized->clusterId = $clusterId;
        if ($existing->fenced) {
            $normalized->fenced = true;
            $normalized->fencingState = 'fenced';
            $normalized->fencingReason = $existing->fencingReason;
            $normalized->readiness = 'fenced';
            $normalized->readinessMessage = 'The control plane is fenced for operator action.';
        }
        if ($normalized->leaderEpoch < $existing->leaderEpoch) {
            throw HttpException::conflict('The provider control-plane leader epoch is older than the recorded epoch.', 'stale_leader_epoch', [
                'recordedLeaderEpoch' => $existing->leaderEpoch,
                'providerLeaderEpoch' => $normalized->leaderEpoch,
            ]);
        }
        if ($normalized->leaderEpoch > $existing->leaderEpoch || ($normalized->leaderNodeId !== '' && $normalized->leaderNodeId !== $existing->leaderNodeId && $existing->leaderEpoch > 0)) {
            $normalized->lastLeaderChangeAt = $normalized->lastLeaderChangeAt ?: $now;
        }
        $this->repo->saveControlPlane($normalized);
        $this->publishDiff($ctx, $existing, $normalized);
        return $this->view($ctx, $normalized);
    }

    /** @return array<string, mixed> */
    public function failover(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCan($ctx, 'failover');
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_FENCING);
        $settings = $this->skywriter->settingsValues($ctx);
        $existing = $this->repo->controlPlane() ?? self::defaultRecord($settings);
        if (self::writeBlockReason($existing) !== '') {
            $reason = self::writeBlockReason($existing);
            throw HttpException::conflict('The Skywriter control plane cannot fail over in its current state.', $reason === 'fenced' ? 'control_plane_fenced' : 'control_plane_not_ready', ['readiness' => $existing->readiness]);
        }
        $clusterId = $existing->clusterId ?: 'skywriter-control';
        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if ($idempotencyKey === '') {
            $idempotencyKey = 'control-plane-failover-' . $clusterId . '-' . $existing->leaderEpoch;
        }
        $request = [
            'clusterId' => $clusterId,
            'haMode' => (string) ($settings['haMode'] ?? $existing->haMode),
            'leaderEpoch' => $existing->leaderEpoch,
            'idempotencyKey' => $idempotencyKey,
        ];
        if (isset($input['simulate']) && is_scalar($input['simulate']) && trim((string) $input['simulate']) !== '') {
            $request['simulate'] = trim((string) $input['simulate']);
        }
        $result = $this->skywriter->providerClient($ctx)->failoverControlPlane($request);
        if (($result['accepted'] ?? false) !== true) {
            $error = trim((string) ($result['error'] ?? 'failover_rejected'));
            if ($error === 'quorum_loss' || $error === 'control_plane_fenced') {
                throw HttpException::conflict((string) ($result['message'] ?? 'The Skywriter control plane rejected the failover request.'), $error, ['reason' => $error]);
            }
            throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider rejected the control-plane failover request.');
        }
        $resultEpoch = max(0, (int) ($result['leaderEpoch'] ?? 0));
        if ($resultEpoch <= 0) {
            throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider returned an invalid failover leader epoch.');
        }
        if ($resultEpoch < $existing->leaderEpoch) {
            throw HttpException::conflict('The provider failover result is older than the recorded leader epoch.', 'stale_leader_epoch', [
                'recordedLeaderEpoch' => $existing->leaderEpoch,
                'providerLeaderEpoch' => $resultEpoch,
            ]);
        }
        if ($resultEpoch === $existing->leaderEpoch && $existing->leaderEpoch > 0 && $existing->lastFailoverAt !== null) {
            return $this->view($ctx, $existing) + ['idempotentReplay' => true];
        }
        $now = Dates::now();
        $statusRaw = is_array($result['status'] ?? null) ? $result['status'] : [];
        $resultToken = trim((string) ($result['fencingToken'] ?? ''));
        if ($resultToken === '') {
            $resultToken = SkywriterProviderContract::fencingTokenFor($resultEpoch, $clusterId);
        }
        $merged = array_replace($existing->toArray(), $statusRaw, [
            'id' => 'control',
            'clusterId' => $clusterId,
            'leaderEpoch' => $resultEpoch,
            'fencingToken' => $resultToken,
            'leaderNodeId' => (string) ($result['leaderNodeId'] ?? ($statusRaw['leaderNodeId'] ?? $existing->leaderNodeId)),
            'lastFailoverAt' => (string) ($result['lastFailoverAt'] ?? $statusRaw['lastFailoverAt'] ?? $now),
            'lastLeaderChangeAt' => (string) ($result['lastLeaderChangeAt'] ?? $statusRaw['lastLeaderChangeAt'] ?? $now),
            'lastHeartbeatAt' => $now,
            'updatedBy' => $ctx->actorId() ?? '',
            'updatedAt' => $now,
            'createdAt' => $existing->createdAt !== '' ? $existing->createdAt : $now,
        ]);
        if ($existing->fenced) {
            $merged['fenced'] = true;
            $merged['fencingState'] = 'fenced';
            $merged['fencingReason'] = $existing->fencingReason;
            $merged['readiness'] = 'fenced';
        }
        $fresh = SkywriterControlPlaneDTO::fromArray($merged);
        $fresh->id = 'control';
        $fresh->clusterId = $clusterId;
        $fresh->leaderEpoch = $resultEpoch;
        $fresh->fencingToken = $resultToken;
        $this->repo->saveControlPlane($fresh);
        $this->publish($ctx, 'control_plane.failover_completed', $this->eventPayload($fresh) + [
            'previousLeaderEpoch' => $existing->leaderEpoch,
            'previousLeaderNodeId' => $existing->leaderNodeId,
        ], 'control-plane-failover-' . $clusterId . '-' . $fresh->leaderEpoch);
        $this->publishDiff($ctx, $existing, $fresh);
        return $this->view($ctx, $fresh);
    }

    /** @return array<string, mixed> */
    public function fence(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCan($ctx, 'fence');
        $settings = $this->skywriter->settingsValues($ctx);
        $existing = $this->repo->controlPlane() ?? self::defaultRecord($settings);
        $reason = trim((string) ($input['reason'] ?? 'operator_fence')) ?: 'operator_fence';
        $allowedReasons = $this->configIds('fencingReasons');
        if ($allowedReasons !== [] && !in_array($reason, $allowedReasons, true)) {
            throw HttpException::validation(['reason' => 'Select a valid fencing reason.']);
        }
        if ($existing->fenced) {
            return $this->view($ctx, $existing) + ['idempotentReplay' => true];
        }
        $now = Dates::now();
        $existing->fenced = true;
        $existing->fencingState = 'fenced';
        $existing->fencingReason = $reason;
        $existing->readiness = 'fenced';
        $existing->readinessMessage = 'The control plane is fenced for operator action.';
        $existing->updatedBy = $ctx->actorId() ?? '';
        $existing->updatedAt = $now;
        $this->repo->saveControlPlane($existing);
        $this->publish($ctx, 'control_plane.fenced', $this->eventPayload($existing), 'control-plane-fenced-' . $existing->leaderEpoch . '-' . $now);
        $this->publish($ctx, 'control_plane.readiness_changed', $this->eventPayload($existing) + ['previousReadiness' => 'ready', 'readiness' => 'fenced'], 'control-plane-readiness-' . $existing->leaderEpoch . '-fenced-' . $now);
        return $this->view($ctx, $existing);
    }

    /** @return array<string, mixed> */
    public function unfence(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCan($ctx, 'unfence');
        $settings = $this->skywriter->settingsValues($ctx);
        $existing = $this->repo->controlPlane() ?? self::defaultRecord($settings);
        if (!$existing->fenced) {
            return $this->view($ctx, $existing) + ['idempotentReplay' => true];
        }
        $previousReadiness = $existing->readiness;
        $now = Dates::now();
        $existing->fenced = false;
        $existing->fencingState = 'unfenced';
        $existing->fencingReason = '';
        if ($existing->quorumStatus === 'quorum_loss') {
            $existing->readiness = 'quorum_loss';
            $existing->readinessMessage = 'The control plane has lost quorum.';
        } elseif ($existing->leaderNodeId === '' || $existing->leaderState === 'no_leader') {
            $existing->readiness = 'no_leader';
            $existing->readinessMessage = 'No control-plane leader is elected.';
        } elseif ($existing->quorumStatus === 'degraded' || $existing->leaderState === 'candidate') {
            $existing->readiness = 'degraded';
            $existing->readinessMessage = 'The control plane is degraded.';
        } else {
            $existing->readiness = 'ready';
            $existing->readinessMessage = 'Control plane is ready.';
        }
        $existing->updatedBy = $ctx->actorId() ?? '';
        $existing->updatedAt = $now;
        $this->repo->saveControlPlane($existing);
        $this->publish($ctx, 'control_plane.unfenced', $this->eventPayload($existing) + ['reason' => trim((string) ($input['reason'] ?? ''))], 'control-plane-unfenced-' . $existing->leaderEpoch . '-' . $now);
        if ($previousReadiness !== $existing->readiness) {
            $this->publish($ctx, 'control_plane.readiness_changed', $this->eventPayload($existing) + ['previousReadiness' => $previousReadiness, 'readiness' => $existing->readiness], 'control-plane-readiness-' . $existing->leaderEpoch . '-' . $existing->readiness . '-' . $now);
        }
        return $this->view($ctx, $existing);
    }

    /** @return array<string, mixed> */
    public function view(AuthContextDTO $ctx, ?SkywriterControlPlaneDTO $record = null): array
    {
        $settings = $this->skywriter->settingsValues($ctx);
        $cp = $record ?? $this->repo->controlPlane() ?? self::defaultRecord($settings);
        $raw = $cp->toArray();
        $raw['haModeLabel'] = $this->labelFor('haModes', $cp->haMode);
        $raw['readinessLabel'] = $this->labelFor('controlPlaneReadinessStates', $cp->readiness);
        $raw['leaderStateLabel'] = $this->labelFor('leaderStates', $cp->leaderState);
        $raw['fencingStateLabel'] = $this->labelFor('fencingStates', $cp->fencingState);
        $raw['fencingReasonLabel'] = $cp->fencingReason !== '' ? $this->labelFor('fencingReasons', $cp->fencingReason) : '';
        $nodes = [];
        foreach ($cp->nodes as $node) {
            $row = is_array($node) ? $node : [];
            $row['roleLabel'] = $this->labelFor('controlPlaneNodeRoles', (string) ($row['role'] ?? ''));
            $row['statusLabel'] = $this->labelFor('controlPlaneNodeStates', (string) ($row['status'] ?? ''));
            $nodes[] = $row;
        }
        $raw['nodes'] = $nodes;
        $maxLag = max(1, (int) ($settings['readReplicaMaxLagSeconds'] ?? 60));
        $raw['readReplica'] = [
            'replicationLagSeconds' => $cp->replicationLagSeconds,
            'maxLagSeconds' => $maxLag,
            'stale' => $cp->replicationLagSeconds > $maxLag,
            'servesStaleOverviewReads' => true,
            'writesAllowed' => false,
            'allowedReadScopes' => ['overview', 'reporting'],
        ];
        $block = self::writeBlockReason($cp);
        $raw['writeBlocked'] = $block !== '';
        $raw['writeBlockReason'] = $block;
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_control_plane', ['id' => 'control', 'scope' => 'platform']);
        $raw['permissions'] = [
            'canManage' => (bool) ($raw['access']['manage'] ?? false),
            'canFailover' => (bool) ($raw['access']['failover'] ?? false),
            'canFence' => (bool) ($raw['access']['fence'] ?? false),
            'canUnfence' => (bool) ($raw['access']['unfence'] ?? false),
            'canRefresh' => (bool) ($raw['access']['refresh'] ?? false),
        ];
        if (!SkywriterPolicies::controlPlaneMutable($ctx)) {
            unset($raw['updatedBy'], $raw['details']);
            $raw['redactedFields'] = ['updatedBy', 'details'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function eventPayload(SkywriterControlPlaneDTO $cp): array
    {
        return [
            'controlPlaneId' => $cp->id,
            'clusterId' => $cp->clusterId,
            'haMode' => $cp->haMode,
            'leaderNodeId' => $cp->leaderNodeId,
            'leaderEpoch' => $cp->leaderEpoch,
            'fencingToken' => $cp->fencingToken,
            'leaderState' => $cp->leaderState,
            'quorumStatus' => $cp->quorumStatus,
            'quorumSize' => $cp->quorumSize,
            'healthyNodes' => $cp->healthyNodes,
            'readiness' => $cp->readiness,
            'fencingState' => $cp->fencingState,
            'fenced' => $cp->fenced,
            'fencingReason' => $cp->fencingReason,
            'lastFailoverAt' => $cp->lastFailoverAt,
            'lastLeaderChangeAt' => $cp->lastLeaderChangeAt,
        ];
    }

    private function publishDiff(AuthContextDTO $ctx, SkywriterControlPlaneDTO $before, SkywriterControlPlaneDTO $after): void
    {
        if ($before->leaderEpoch !== $after->leaderEpoch || $before->leaderNodeId !== $after->leaderNodeId) {
            $this->publish($ctx, 'control_plane.leader_changed', $this->eventPayload($after) + [
                'previousLeaderEpoch' => $before->leaderEpoch,
                'previousLeaderNodeId' => $before->leaderNodeId,
            ], 'control-plane-leader-' . $after->leaderEpoch . '-' . $after->leaderNodeId);
        }
        if ($before->readiness !== $after->readiness || $before->quorumStatus !== $after->quorumStatus) {
            $this->publish($ctx, 'control_plane.readiness_changed', $this->eventPayload($after) + [
                'previousReadiness' => $before->readiness,
                'readiness' => $after->readiness,
                'previousQuorumStatus' => $before->quorumStatus,
            ], 'control-plane-readiness-' . $after->leaderEpoch . '-' . $after->readiness . '-' . $after->quorumStatus . '-' . $after->updatedAt);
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

    /** @param array<string, mixed> $payload */
    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
            // Projection failures must not roll back persisted control-plane metadata.
        }
    }
}
