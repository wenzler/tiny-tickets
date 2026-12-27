<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Platform-scoped Skywriter control-plane HA projection. Stores bounded
 * non-secret topology/readiness/fencing metadata only; leader election and
 * PostgreSQL/quorum management remain external to Tiny Tickets core.
 */
final class SkywriterControlPlaneDTO
{
    public const HA_MODES = ['single', 'leader_standby'];
    public const READINESS_STATES = ['ready', 'degraded', 'no_leader', 'quorum_loss', 'fenced', 'unknown'];
    public const NODE_ROLES = ['api', 'worker', 'standby'];
    public const NODE_STATES = ['healthy', 'degraded', 'down', 'unknown'];

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<string, mixed> $details
     */
    public function __construct(
        public string $id = 'control',
        public string $clusterId = '',
        public string $haMode = 'single',
        public string $leaderNodeId = '',
        public int $leaderEpoch = 0,
        public string $fencingToken = '',
        public string $leaderState = 'unknown',
        public string $quorumStatus = 'unknown',
        public int $quorumSize = 1,
        public int $healthyNodes = 0,
        public array $nodes = [],
        public int $replicationLagSeconds = 0,
        public string $readiness = 'unknown',
        public string $readinessMessage = '',
        public string $providerApiVersion = '',
        public string $version = '',
        public string $compatibility = 'unknown',
        public string $fencingState = 'unfenced',
        public bool $fenced = false,
        public string $fencingReason = '',
        public ?string $lastFailoverAt = null,
        public ?string $lastLeaderChangeAt = null,
        public ?string $lastHeartbeatAt = null,
        public array $details = [],
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $haMode = (string) ($data['haMode'] ?? 'single');
        $readiness = (string) ($data['readiness'] ?? 'unknown');
        $leaderState = (string) ($data['leaderState'] ?? 'unknown');
        $fencingState = (string) ($data['fencingState'] ?? ($data['fenced'] ?? false ? 'fenced' : 'unfenced'));
        $compatibility = (string) ($data['compatibility'] ?? 'unknown');
        $nodes = [];
        foreach ((is_array($data['nodes'] ?? null) ? $data['nodes'] : []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $role = (string) ($row['role'] ?? 'api');
            $state = (string) ($row['status'] ?? 'unknown');
            $nodes[] = [
                'nodeId' => mb_substr(trim((string) ($row['nodeId'] ?? '')), 0, 120),
                'role' => in_array($role, self::NODE_ROLES, true) ? $role : 'api',
                'status' => in_array($state, self::NODE_STATES, true) ? $state : 'unknown',
                'leader' => (bool) ($row['leader'] ?? false),
                'replicationLagSeconds' => max(0, (int) ($row['replicationLagSeconds'] ?? 0)),
                'version' => mb_substr(trim((string) ($row['version'] ?? '')), 0, 80),
                'compatibility' => in_array((string) ($row['compatibility'] ?? 'unknown'), ['compatible', 'incompatible', 'unknown'], true)
                    ? (string) ($row['compatibility'] ?? 'unknown') : 'unknown',
                'lastHeartbeatAt' => isset($row['lastHeartbeatAt']) && is_scalar($row['lastHeartbeatAt']) ? (string) $row['lastHeartbeatAt'] : null,
            ];
            if (count($nodes) >= 16) {
                break;
            }
        }
        $details = [];
        foreach ((is_array($data['details'] ?? null) ? $data['details'] : []) as $key => $value) {
            if (is_string($key) && (is_scalar($value) || $value === null)) {
                $details[$key] = is_string($value) ? mb_substr($value, 0, 200) : $value;
            }
            if (count($details) >= 30) {
                break;
            }
        }
        return new self(
            (string) ($data['id'] ?? 'control') ?: 'control',
            (string) ($data['clusterId'] ?? ''),
            in_array($haMode, self::HA_MODES, true) ? $haMode : 'single',
            (string) ($data['leaderNodeId'] ?? ''),
            max(0, (int) ($data['leaderEpoch'] ?? 0)),
            (string) ($data['fencingToken'] ?? ''),
            $leaderState !== '' ? $leaderState : 'unknown',
            (string) ($data['quorumStatus'] ?? 'unknown'),
            max(1, (int) ($data['quorumSize'] ?? 1)),
            max(0, (int) ($data['healthyNodes'] ?? 0)),
            $nodes,
            max(0, (int) ($data['replicationLagSeconds'] ?? 0)),
            in_array($readiness, self::READINESS_STATES, true) ? $readiness : 'unknown',
            mb_substr(trim((string) ($data['readinessMessage'] ?? '')), 0, 500),
            (string) ($data['providerApiVersion'] ?? ''),
            (string) ($data['version'] ?? ''),
            in_array($compatibility, ['compatible', 'incompatible', 'unknown'], true) ? $compatibility : 'unknown',
            $fencingState,
            (bool) ($data['fenced'] ?? ($fencingState === 'fenced')),
            mb_substr(trim((string) ($data['fencingReason'] ?? '')), 0, 80),
            $nullable('lastFailoverAt'),
            $nullable('lastLeaderChangeAt'),
            $nullable('lastHeartbeatAt'),
            $details,
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'clusterId' => $this->clusterId,
            'haMode' => $this->haMode,
            'leaderNodeId' => $this->leaderNodeId,
            'leaderEpoch' => $this->leaderEpoch,
            'fencingToken' => $this->fencingToken,
            'leaderState' => $this->leaderState,
            'quorumStatus' => $this->quorumStatus,
            'quorumSize' => $this->quorumSize,
            'healthyNodes' => $this->healthyNodes,
            'nodes' => array_values($this->nodes),
            'replicationLagSeconds' => $this->replicationLagSeconds,
            'readiness' => $this->readiness,
            'readinessMessage' => $this->readinessMessage,
            'providerApiVersion' => $this->providerApiVersion,
            'version' => $this->version,
            'compatibility' => $this->compatibility,
            'fencingState' => $this->fencingState,
            'fenced' => $this->fenced,
            'fencingReason' => $this->fencingReason,
            'lastFailoverAt' => $this->lastFailoverAt,
            'lastLeaderChangeAt' => $this->lastLeaderChangeAt,
            'lastHeartbeatAt' => $this->lastHeartbeatAt,
            'details' => $this->details,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
