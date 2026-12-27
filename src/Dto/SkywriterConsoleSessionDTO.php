<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped console session request/audit record; only the token hash is stored. */
final class SkywriterConsoleSessionDTO
{
    public const STATUSES = ['requested', 'active', 'ended', 'expired'];
    public const PROTOCOLS = ['vnc', 'spice'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $vmId,
        public string $siteId = '',
        public string $protocol = 'vnc',
        public string $gatewayUrl = '',
        public string $tokenHash = '',
        public string $status = 'requested',
        public string $expiresAt = '',
        public ?string $startedAt = null,
        public ?string $endedAt = null,
        public ?string $endedBy = null,
        public ?string $origin = null,
        public string $createdBy = '',
        public string $createdByName = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public string $signingKeyId = '',
        public int $signingKeyVersion = 0,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'requested');
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['vmId'] ?? ''),
            (string) ($data['siteId'] ?? ''), (string) ($data['protocol'] ?? 'vnc'),
            (string) ($data['gatewayUrl'] ?? ''), (string) ($data['tokenHash'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'requested',
            (string) ($data['expiresAt'] ?? ''), $nullable('startedAt'), $nullable('endedAt'),
            $nullable('endedBy'), $nullable('origin'),
            (string) ($data['createdBy'] ?? ''), (string) ($data['createdByName'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
            (string) ($data['signingKeyId'] ?? ''), max(0, (int) ($data['signingKeyVersion'] ?? 0)),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'vmId' => $this->vmId,
            'siteId' => $this->siteId, 'protocol' => $this->protocol, 'gatewayUrl' => $this->gatewayUrl,
            'tokenHash' => $this->tokenHash, 'status' => $this->status, 'expiresAt' => $this->expiresAt,
            'startedAt' => $this->startedAt, 'endedAt' => $this->endedAt, 'endedBy' => $this->endedBy,
            'origin' => $this->origin, 'createdBy' => $this->createdBy, 'createdByName' => $this->createdByName,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
            'signingKeyId' => $this->signingKeyId, 'signingKeyVersion' => $this->signingKeyVersion,
        ];
    }
}
