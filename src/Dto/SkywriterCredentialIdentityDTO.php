<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Platform-scoped certificate/key identity metadata for site cells, host agents and console gateway. */
final class SkywriterCredentialIdentityDTO
{
    public const TARGET_TYPES = ['site_cell', 'host_agent', 'console_gateway'];
    public const STATUSES = ['active', 'rotating', 'revoked', 'expired'];

    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $id,
        public string $targetType = 'site_cell',
        public string $targetId = '',
        public string $siteId = '',
        public string $status = 'active',
        public string $enrollmentId = '',
        public string $certificateSerial = '',
        public string $fingerprintSha256 = '',
        public string $subject = '',
        public string $issuer = '',
        public string $notBefore = '',
        public string $notAfter = '',
        public string $secretRefId = '',
        public string $keyRef = '',
        public string $keyId = '',
        public int $keyVersion = 0,
        public int $rotationSerial = 0,
        public string $lastRotatedAt = '',
        public string $expiresAt = '',
        public string $revokedAt = '',
        public string $revokeReason = '',
        public string $operationId = '',
        public array $metadata = [],
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $targetType = (string) ($data['targetType'] ?? 'site_cell');
        if (!in_array($targetType, self::TARGET_TYPES, true)) $targetType = 'site_cell';
        $status = (string) ($data['status'] ?? 'active');
        if (!in_array($status, self::STATUSES, true)) $status = 'revoked';
        return new self(
            (string) ($data['id'] ?? ''), $targetType, (string) ($data['targetId'] ?? ''), (string) ($data['siteId'] ?? ''),
            $status, (string) ($data['enrollmentId'] ?? ''), (string) ($data['certificateSerial'] ?? ''),
            (string) ($data['fingerprintSha256'] ?? ''), (string) ($data['subject'] ?? ''), (string) ($data['issuer'] ?? ''),
            (string) ($data['notBefore'] ?? ''), (string) ($data['notAfter'] ?? ''), (string) ($data['secretRefId'] ?? ''),
            (string) ($data['keyRef'] ?? ''), (string) ($data['keyId'] ?? ''), max(0, (int) ($data['keyVersion'] ?? 0)),
            max(0, (int) ($data['rotationSerial'] ?? 0)), (string) ($data['lastRotatedAt'] ?? ''),
            (string) ($data['expiresAt'] ?? ''), (string) ($data['revokedAt'] ?? ''), (string) ($data['revokeReason'] ?? ''),
            (string) ($data['operationId'] ?? ''), is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            (string) ($data['createdBy'] ?? ''), (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'targetType' => $this->targetType, 'targetId' => $this->targetId, 'siteId' => $this->siteId,
            'status' => $this->status, 'enrollmentId' => $this->enrollmentId, 'certificateSerial' => $this->certificateSerial,
            'fingerprintSha256' => $this->fingerprintSha256, 'subject' => $this->subject, 'issuer' => $this->issuer,
            'notBefore' => $this->notBefore, 'notAfter' => $this->notAfter, 'secretRefId' => $this->secretRefId,
            'keyRef' => $this->keyRef, 'keyId' => $this->keyId, 'keyVersion' => $this->keyVersion,
            'rotationSerial' => $this->rotationSerial, 'lastRotatedAt' => $this->lastRotatedAt, 'expiresAt' => $this->expiresAt,
            'revokedAt' => $this->revokedAt, 'revokeReason' => $this->revokeReason, 'operationId' => $this->operationId,
            'metadata' => $this->metadata, 'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
