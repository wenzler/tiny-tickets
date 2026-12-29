<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Scoped capability RBAC assignment: principal + role + scope + validity.
 * Stored/transfer conversion is handled offline by bin/migrate-framework-model.
 */
final class CapabilityAssignmentDTO
{
    public const SCOPE_TYPES = ['global', 'platform', 'all_tenants', 'tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'queue', 'ci', 'project', 'drawer', 'service', 'resource'];
    public const PRINCIPAL_KINDS = ['user', 'service_account', 'delegated_app', 'actorless_provider'];

    /** @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $principalId,
        public readonly string $principalKind,
        public readonly string $roleId,
        public readonly string $scopeType = 'tenant',
        public readonly ?string $scopeId = null,
        public readonly ?string $tenantId = null,
        public readonly ?string $validFrom = null,
        public readonly ?string $validUntil = null,
        public readonly ?string $rolePackVersion = null,
        public readonly array $metadata = [],
        public readonly string $id = '',
    ) {
        if (trim($principalId) === '') {
            throw new InvalidArgumentException('Capability assignment requires a principalId.');
        }
        if (!in_array($principalKind, self::PRINCIPAL_KINDS, true)) {
            throw new InvalidArgumentException('Invalid capability assignment principalKind: ' . $principalKind);
        }
        if (trim($roleId) === '') {
            throw new InvalidArgumentException('Capability assignment requires a roleId.');
        }
        if (!in_array($scopeType, self::SCOPE_TYPES, true)) {
            throw new InvalidArgumentException('Invalid capability assignment scopeType: ' . $scopeType);
        }
        if (!in_array($scopeType, ['global', 'platform', 'all_tenants', 'tenant'], true) && ($scopeId === null || trim($scopeId) === '')) {
            throw new InvalidArgumentException('Capability assignment scopeType ' . $scopeType . ' requires a scopeId.');
        }
        $from = null;
        $until = null;
        foreach ([$validFrom, $validUntil] as $date) {
            if ($date !== null && trim($date) !== '') {
                try {
                    $parsed = new DateTimeImmutable($date);
                } catch (\Throwable) {
                    throw new InvalidArgumentException('Invalid capability assignment validity timestamp: ' . $date);
                }
                if ($from === null && $date === $validFrom) {
                    $from = $parsed;
                } else {
                    $until = $parsed;
                }
            }
        }
        if ($from !== null && $until !== null && $from > $until) {
            throw new InvalidArgumentException('Capability assignment validFrom must not be after validUntil.');
        }
    }

    public static function fromArray(array $data): self
    {
        $scope = is_array($data['scope'] ?? null) ? $data['scope'] : [];
        $scopeType = strtolower(trim((string) ($data['scopeType'] ?? ($scope['type'] ?? 'tenant'))));
        $scopeId = $data['scopeId'] ?? ($scope['id'] ?? null);
        $scopeId = is_string($scopeId) && trim($scopeId) !== '' ? trim($scopeId) : null;
        if (in_array($scopeType, ['global', 'platform', 'all_tenants'], true)) {
            $scopeId = null;
        }
        return new self(
            principalId: trim((string) ($data['principalId'] ?? '')),
            principalKind: strtolower(trim((string) ($data['principalKind'] ?? 'user'))),
            roleId: trim((string) ($data['roleId'] ?? '')),
            scopeType: $scopeType,
            scopeId: $scopeId,
            tenantId: isset($data['tenantId']) && is_string($data['tenantId']) && trim($data['tenantId']) !== '' ? trim($data['tenantId']) : null,
            validFrom: isset($data['validFrom']) && is_string($data['validFrom']) && trim($data['validFrom']) !== '' ? trim($data['validFrom']) : null,
            validUntil: isset($data['validUntil']) && is_string($data['validUntil']) && trim($data['validUntil']) !== '' ? trim($data['validUntil']) : null,
            rolePackVersion: isset($data['rolePackVersion']) && is_scalar($data['rolePackVersion']) ? (string) $data['rolePackVersion'] : null,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            id: trim((string) ($data['id'] ?? '')),
        );
    }

    public function isActiveAt(DateTimeImmutable $now): bool
    {
        try {
            if ($this->validFrom !== null && $now < new DateTimeImmutable($this->validFrom)) {
                return false;
            }
            if ($this->validUntil !== null && $now > new DateTimeImmutable($this->validUntil)) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }
        return true;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'principalId' => $this->principalId,
            'principalKind' => $this->principalKind,
            'roleId' => $this->roleId,
            'scopeType' => $this->scopeType,
            'scopeId' => $this->scopeId,
            'tenantId' => $this->tenantId,
            'validFrom' => $this->validFrom,
            'validUntil' => $this->validUntil,
            'rolePackVersion' => $this->rolePackVersion,
            'metadata' => $this->metadata,
        ];
    }
}
