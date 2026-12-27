<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Platform-scoped Skywriter site-cell record. Stores only safe identity,
 * lifecycle, topology, snapshot and autonomy metadata; certificate/key/token
 * values are never accepted or persisted.
 */
final class SkywriterSiteCellDTO
{
    public const STATUSES = ['pending', 'enrolled', 'online', 'degraded', 'offline', 'revoked'];
    public const ROLES = ['primary', 'relay'];
    public const AUTONOMY_MODES = ['full', 'limited', 'observe'];

    /**
     * @param string[] $snapshotTargets
     * @param string[] $allowedSharedScopes
     * @param string[] $capabilities
     * @param string[] $secretRefIds
     */
    public function __construct(
        public string $id,
        public string $siteId,
        public string $name = '',
        public string $role = 'primary',
        public string $status = 'pending',
        public string $agentVersion = '',
        public string $apiVersion = 'v1',
        public string $apiContractVersion = '',
        public string $protocol = 'https_mtls',
        public ?string $lastHeartbeatAt = null,
        public string $lastSnapshotId = '',
        public int $lastSnapshotGeneration = 0,
        public string $lastSnapshotDigest = '',
        public ?string $lastSnapshotIssuedAt = null,
        public ?string $lastSnapshotValidUntil = null,
        public string $autonomyMode = 'full',
        public int $maxOfflineSeconds = 900,
        public string $upstreamCellId = '',
        public array $snapshotTargets = [],
        public array $allowedSharedScopes = [],
        public array $capabilities = [],
        public array $secretRefIds = [],
        public int $rotationSerial = 0,
        public ?string $rotatedAt = null,
        public ?string $enrolledAt = null,
        public ?string $revokedAt = null,
        public ?string $lastLocalReconcileAt = null,
        public int $bufferedEvents = 0,
        public string $lastRelayStatus = '',
        public ?string $lastRelaySnapshotId = null,
        public int $lastRelayGeneration = 0,
        public ?string $lastRelayAcknowledgedAt = null,
        public ?int $relayLagSeconds = null,
        public ?string $lastError = null,
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'pending');
        $role = (string) ($data['role'] ?? 'primary');
        $autonomyMode = (string) ($data['autonomyMode'] ?? 'full');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            (string) ($data['name'] ?? ''),
            in_array($role, self::ROLES, true) ? $role : 'primary',
            in_array($status, self::STATUSES, true) ? $status : 'pending',
            (string) ($data['agentVersion'] ?? ''),
            (string) ($data['apiVersion'] ?? 'v1'),
            (string) ($data['apiContractVersion'] ?? ''),
            (string) ($data['protocol'] ?? 'https_mtls'),
            $nullable('lastHeartbeatAt'),
            (string) ($data['lastSnapshotId'] ?? ''),
            max(0, (int) ($data['lastSnapshotGeneration'] ?? 0)),
            (string) ($data['lastSnapshotDigest'] ?? ''),
            $nullable('lastSnapshotIssuedAt'),
            $nullable('lastSnapshotValidUntil'),
            in_array($autonomyMode, self::AUTONOMY_MODES, true) ? $autonomyMode : 'full',
            max(1, (int) ($data['maxOfflineSeconds'] ?? 900)),
            (string) ($data['upstreamCellId'] ?? ''),
            self::stringList($data['snapshotTargets'] ?? []),
            self::stringList($data['allowedSharedScopes'] ?? []),
            self::stringList($data['capabilities'] ?? []),
            self::stringList($data['secretRefIds'] ?? []),
            max(0, (int) ($data['rotationSerial'] ?? 0)),
            $nullable('rotatedAt'),
            $nullable('enrolledAt'),
            $nullable('revokedAt'),
            $nullable('lastLocalReconcileAt'),
            max(0, (int) ($data['bufferedEvents'] ?? 0)),
            (string) ($data['lastRelayStatus'] ?? ''),
            $nullable('lastRelaySnapshotId'),
            max(0, (int) ($data['lastRelayGeneration'] ?? 0)),
            $nullable('lastRelayAcknowledgedAt'),
            isset($data['relayLagSeconds']) && $data['relayLagSeconds'] !== '' ? max(0, (int) $data['relayLagSeconds']) : null,
            $nullable('lastError'),
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return string[] */
    private static function stringList(mixed $value): array
    {
        $out = [];
        foreach ((is_array($value) ? $value : []) as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $text = trim((string) $item);
                if (!in_array($text, $out, true)) {
                    $out[] = $text;
                }
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'siteId' => $this->siteId,
            'name' => $this->name,
            'role' => $this->role,
            'status' => $this->status,
            'agentVersion' => $this->agentVersion,
            'apiVersion' => $this->apiVersion,
            'apiContractVersion' => $this->apiContractVersion,
            'protocol' => $this->protocol,
            'lastHeartbeatAt' => $this->lastHeartbeatAt,
            'lastSnapshotId' => $this->lastSnapshotId,
            'lastSnapshotGeneration' => $this->lastSnapshotGeneration,
            'lastSnapshotDigest' => $this->lastSnapshotDigest,
            'lastSnapshotIssuedAt' => $this->lastSnapshotIssuedAt,
            'lastSnapshotValidUntil' => $this->lastSnapshotValidUntil,
            'autonomyMode' => $this->autonomyMode,
            'maxOfflineSeconds' => $this->maxOfflineSeconds,
            'upstreamCellId' => $this->upstreamCellId,
            'snapshotTargets' => array_values($this->snapshotTargets),
            'allowedSharedScopes' => array_values($this->allowedSharedScopes),
            'capabilities' => array_values($this->capabilities),
            'secretRefIds' => array_values($this->secretRefIds),
            'rotationSerial' => $this->rotationSerial,
            'rotatedAt' => $this->rotatedAt,
            'enrolledAt' => $this->enrolledAt,
            'revokedAt' => $this->revokedAt,
            'lastLocalReconcileAt' => $this->lastLocalReconcileAt,
            'bufferedEvents' => $this->bufferedEvents,
            'lastRelayStatus' => $this->lastRelayStatus,
            'lastRelaySnapshotId' => $this->lastRelaySnapshotId,
            'lastRelayGeneration' => $this->lastRelayGeneration,
            'lastRelayAcknowledgedAt' => $this->lastRelayAcknowledgedAt,
            'relayLagSeconds' => $this->relayLagSeconds,
            'lastError' => $this->lastError,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
