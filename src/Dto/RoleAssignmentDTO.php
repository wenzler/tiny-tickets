<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

use TinyTickets\Support\Roles;

/**
 * A role granted to a user within a scope: tenant-wide, a support queue
 * (support group) or a specific configuration item (CI).
 */
final class RoleAssignmentDTO
{
    public const SCOPE_GLOBAL = 'global';
    public const SCOPE_PLATFORM = 'platform';
    public const SCOPE_ALL_TENANTS = 'all_tenants';
    public const SCOPE_TENANT = 'tenant';
    public const SCOPE_QUEUE = 'queue';
    public const SCOPE_CI = 'ci';
    public const SCOPE_PROJECT = 'project';
    public const SCOPE_DRAWER = 'drawer';
    public const SCOPE_TEAM = 'team';
    public const SCOPE_ADMIN_AREA = 'admin_area';
    public const SCOPE_TYPES = [self::SCOPE_GLOBAL, self::SCOPE_PLATFORM, self::SCOPE_ALL_TENANTS, self::SCOPE_TENANT, self::SCOPE_QUEUE, self::SCOPE_CI, self::SCOPE_PROJECT, self::SCOPE_DRAWER, self::SCOPE_TEAM, self::SCOPE_ADMIN_AREA];

    public function __construct(
        public string $role,
        public string $scopeType = self::SCOPE_TENANT,
        public ?string $scopeId = null,
    ) {
        $this->role = Roles::canonical($this->role);
        if ($this->role === Roles::MASTER) {
            $this->scopeType = self::SCOPE_GLOBAL;
            $this->scopeId = null;
        } elseif ($this->role === Roles::PLATFORM_ADMIN) {
            $this->scopeType = self::SCOPE_PLATFORM;
            $this->scopeId = null;
        } elseif ($this->scopeType === self::SCOPE_GLOBAL) {
            $this->scopeType = self::SCOPE_TENANT;
            $this->scopeId = null;
        } elseif (in_array($this->scopeType, [self::SCOPE_PLATFORM, self::SCOPE_ALL_TENANTS], true)) {
            $this->scopeId = null;
        }
    }

    public static function fromArray(mixed $data): ?self
    {
        if (is_string($data)) {
            $role = Roles::canonical($data);
            return $role !== '' ? new self($role, self::SCOPE_TENANT, null) : null;
        }
        if (!is_array($data) || !is_string($data['role'] ?? null) || trim($data['role']) === '') {
            return null;
        }
        $scopeType = is_string($data['scopeType'] ?? null) ? strtolower(trim($data['scopeType'])) : self::SCOPE_TENANT;
        if (!in_array($scopeType, self::SCOPE_TYPES, true)) {
            $scopeType = self::SCOPE_TENANT;
        }
        $scopeId = isset($data['scopeId']) && is_string($data['scopeId']) && trim($data['scopeId']) !== ''
            ? trim($data['scopeId'])
            : null;
        if (in_array($scopeType, [self::SCOPE_GLOBAL, self::SCOPE_PLATFORM, self::SCOPE_ALL_TENANTS], true)) {
            $scopeId = null;
        }
        return new self(Roles::canonical((string) $data['role']), $scopeType, $scopeId);
    }

    public function toArray(): array
    {
        return [
            'role' => $this->role,
            'scopeType' => $this->scopeType,
            'scopeId' => in_array($this->scopeType, [self::SCOPE_GLOBAL, self::SCOPE_PLATFORM, self::SCOPE_ALL_TENANTS], true) ? null : $this->scopeId,
        ];
    }

    public function key(): string
    {
        return $this->role . '|' . $this->scopeType . '|' . ($this->scopeId ?? '');
    }
}
