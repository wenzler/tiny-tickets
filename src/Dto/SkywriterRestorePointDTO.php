<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Bounded backup restore-point metadata; never contains payloads or secret values. */
final class SkywriterRestorePointDTO
{
    public const STATUSES = ['pending', 'running', 'succeeded', 'failed', 'expired'];
    public const VERIFICATION_STATES = ['unverified', 'verified', 'failed', 'corrupt', 'missing', 'expired'];

    /** @param string[] $resourceTypes @param array<string, mixed> $manifest */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $backupPolicyId,
        public string $scope = 'tenant',
        public string $scopeId = '',
        public string $siteId = '',
        public array $resourceTypes = [],
        public string $provider = 'local',
        public string $externalId = '',
        public string $manifestChecksum = '',
        public int $sizeBytes = 0,
        public array $manifest = [],
        public string $status = 'succeeded',
        public string $verificationStatus = 'unverified',
        public string $verifiedAt = '',
        public string $generatedAt = '',
        public string $expiresAt = '',
        public bool $immutable = true,
        public bool $offsite = false,
        public string $secretRefId = '',
        public string $operationId = '',
        public string $error = '',
        public string $createdBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $status = (string) ($data['status'] ?? 'succeeded');
        if (!in_array($status, self::STATUSES, true)) $status = 'failed';
        $verification = (string) ($data['verificationStatus'] ?? 'unverified');
        if (!in_array($verification, self::VERIFICATION_STATES, true)) $verification = 'unverified';
        $list = static function (mixed $raw): array {
            $out = [];
            foreach ((is_array($raw) ? $raw : []) as $item) {
                if (is_scalar($item) && trim((string) $item) !== '' && !in_array(trim((string) $item), $out, true)) $out[] = trim((string) $item);
            }
            return $out;
        };
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['backupPolicyId'] ?? ''),
            (string) ($data['scope'] ?? 'tenant'), (string) ($data['scopeId'] ?? ''), (string) ($data['siteId'] ?? ''),
            $list($data['resourceTypes'] ?? []), (string) ($data['provider'] ?? 'local'),
            (string) ($data['externalId'] ?? ''), (string) ($data['manifestChecksum'] ?? ''),
            max(0, (int) ($data['sizeBytes'] ?? 0)), is_array($data['manifest'] ?? null) ? $data['manifest'] : [],
            $status, $verification, (string) ($data['verifiedAt'] ?? ''), (string) ($data['generatedAt'] ?? ''),
            (string) ($data['expiresAt'] ?? ''), (bool) ($data['immutable'] ?? true), (bool) ($data['offsite'] ?? false),
            (string) ($data['secretRefId'] ?? ''), (string) ($data['operationId'] ?? ''), (string) ($data['error'] ?? ''),
            (string) ($data['createdBy'] ?? ''), (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'backupPolicyId' => $this->backupPolicyId,
            'scope' => $this->scope, 'scopeId' => $this->scopeId, 'siteId' => $this->siteId,
            'resourceTypes' => array_values($this->resourceTypes), 'provider' => $this->provider,
            'externalId' => $this->externalId, 'manifestChecksum' => $this->manifestChecksum,
            'sizeBytes' => $this->sizeBytes, 'manifest' => $this->manifest, 'status' => $this->status,
            'verificationStatus' => $this->verificationStatus, 'verifiedAt' => $this->verifiedAt,
            'generatedAt' => $this->generatedAt, 'expiresAt' => $this->expiresAt,
            'immutable' => $this->immutable, 'offsite' => $this->offsite, 'secretRefId' => $this->secretRefId,
            'operationId' => $this->operationId, 'error' => $this->error, 'createdBy' => $this->createdBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
