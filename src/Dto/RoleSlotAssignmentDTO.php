<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

use DateTimeImmutable;
use InvalidArgumentException;

/** Contextual role-slot assignment tied to one object/workspace and validity window. */
final class RoleSlotAssignmentDTO
{
    public const PRINCIPAL_KINDS = ['user', 'service_account', 'delegated_app', 'actorless_provider'];

    /** @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $slotId,
        public readonly string $objectType,
        public readonly string $objectId,
        public readonly string $principalId,
        public readonly string $principalKind = 'user',
        public readonly ?string $validFrom = null,
        public readonly ?string $validUntil = null,
        public readonly ?string $delegatedFrom = null,
        public readonly ?string $workspaceId = null,
        public readonly bool $active = true,
        public readonly array $metadata = [],
        public readonly string $id = '',
    ) {
        foreach ([
            'tenantId' => $tenantId,
            'slotId' => $slotId,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'principalId' => $principalId,
        ] as $field => $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException('Role slot assignment requires ' . $field . '.');
            }
        }
        if (!in_array($principalKind, self::PRINCIPAL_KINDS, true)) {
            throw new InvalidArgumentException('Invalid role slot assignment principalKind: ' . $principalKind);
        }
        $from = null;
        $until = null;
        foreach ([$validFrom, $validUntil] as $date) {
            if ($date !== null && trim($date) !== '') {
                try {
                    $parsed = new DateTimeImmutable($date);
                } catch (\Throwable) {
                    throw new InvalidArgumentException('Invalid role slot assignment validity timestamp: ' . $date);
                }
                if ($from === null && $date === $validFrom) {
                    $from = $parsed;
                } else {
                    $until = $parsed;
                }
            }
        }
        if ($from !== null && $until !== null && $from > $until) {
            throw new InvalidArgumentException('Role slot assignment validFrom must not be after validUntil.');
        }
    }

    public static function fromArray(array $data): self
    {
        return new self(
            tenantId: trim((string) ($data['tenantId'] ?? $data['tenant_id'] ?? '')),
            slotId: trim((string) ($data['slotId'] ?? $data['slot_id'] ?? '')),
            objectType: trim((string) ($data['objectType'] ?? $data['object_type'] ?? '')),
            objectId: trim((string) ($data['objectId'] ?? $data['object_id'] ?? '')),
            principalId: trim((string) ($data['principalId'] ?? $data['principal_id'] ?? '')),
            principalKind: strtolower(trim((string) ($data['principalKind'] ?? $data['principal_kind'] ?? 'user'))),
            validFrom: isset($data['validFrom']) && is_string($data['validFrom']) && trim($data['validFrom']) !== '' ? trim($data['validFrom']) : null,
            validUntil: isset($data['validUntil']) && is_string($data['validUntil']) && trim($data['validUntil']) !== '' ? trim($data['validUntil']) : null,
            delegatedFrom: isset($data['delegatedFrom']) && is_string($data['delegatedFrom']) && trim($data['delegatedFrom']) !== '' ? trim($data['delegatedFrom']) : null,
            workspaceId: isset($data['workspaceId']) && is_string($data['workspaceId']) && trim($data['workspaceId']) !== '' ? trim($data['workspaceId']) : null,
            active: !array_key_exists('active', $data) || (bool) $data['active'],
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            id: trim((string) ($data['id'] ?? '')),
        );
    }

    public function isActiveAt(DateTimeImmutable $now): bool
    {
        if (!$this->active) {
            return false;
        }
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
            'tenantId' => $this->tenantId,
            'slotId' => $this->slotId,
            'objectType' => $this->objectType,
            'objectId' => $this->objectId,
            'principalId' => $this->principalId,
            'principalKind' => $this->principalKind,
            'validFrom' => $this->validFrom,
            'validUntil' => $this->validUntil,
            'delegatedFrom' => $this->delegatedFrom,
            'workspaceId' => $this->workspaceId,
            'active' => $this->active,
            'metadata' => $this->metadata,
        ];
    }
}
