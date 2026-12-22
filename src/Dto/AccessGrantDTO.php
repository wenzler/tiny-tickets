<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * One additive object access grant. Grants attach a role to a principal for
 * one object in one tenant; domain policy hooks interpret the role. Ownership
 * is not forced into grants and stays a policy hook where an app prefers it.
 */
final class AccessGrantDTO
{
    public const PRINCIPAL_USER = 'user';
    public const PRINCIPAL_GROUP = 'group';
    public const PRINCIPAL_DIRECTORY_GROUP = 'directory_group';
    public const PRINCIPAL_TYPES = [
        self::PRINCIPAL_USER,
        self::PRINCIPAL_GROUP,
        self::PRINCIPAL_DIRECTORY_GROUP,
    ];

    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $appId,
        public string $objectType,
        public string $objectId,
        public string $principalType,
        public string $principalId,
        public string $role,
        public string $createdAt,
        public string $updatedAt,
        public array $metadata = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $principalType = strtolower(trim((string) ($data['principalType'] ?? '')));
        if (!in_array($principalType, self::PRINCIPAL_TYPES, true)) {
            $principalType = '';
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            trim((string) ($data['appId'] ?? '')),
            strtolower(trim((string) ($data['objectType'] ?? ''))),
            trim((string) ($data['objectId'] ?? '')),
            $principalType,
            trim((string) ($data['principalId'] ?? '')),
            trim((string) ($data['role'] ?? '')),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'appId' => $this->appId,
            'objectType' => $this->objectType,
            'objectId' => $this->objectId,
            'principalType' => $this->principalType,
            'principalId' => $this->principalId,
            'role' => $this->role,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'metadata' => $this->metadata,
        ];
    }

    public function key(): string
    {
        return $this->principalType . '|' . mb_strtolower($this->principalId) . '|' . $this->role;
    }
}
