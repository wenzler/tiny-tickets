<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** App-owned contextual accountability/decision role slot (e.g. PRINCE2 board/ITIL ownership). */
final class RoleSlotDefinition
{
    /** @param string[] $allowedPrincipalKinds @param string[] $incompatibleWith @param string[] $decisionRights @param array<string,mixed> $metadata @param PolicyCondition[] $eligibility */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $objectType,
        public readonly array $allowedPrincipalKinds = ['user'],
        public readonly int $minOccupants = 1,
        public readonly int $maxOccupants = 1,
        public readonly array $incompatibleWith = [],
        public readonly array $decisionRights = [],
        public readonly bool $delegable = false,
        public readonly array $metadata = [],
        public readonly array $eligibility = [],
        public readonly ?string $workspaceScope = null,
        public readonly int $maxDelegationDepth = 1,
    ) {
        if (trim($id) === '' || trim($label) === '' || trim($objectType) === '') {
            throw new InvalidArgumentException('Role slot requires id, label and objectType.');
        }
        if ($minOccupants < 0 || $maxOccupants < 1 || $maxOccupants < $minOccupants) {
            throw new InvalidArgumentException('Invalid role slot occupant bounds for ' . $id);
        }
        foreach ($eligibility as $condition) {
            if (!$condition instanceof PolicyCondition) {
                throw new InvalidArgumentException('Role slot ' . $id . ' contains an invalid eligibility condition.');
            }
        }
        if ($maxDelegationDepth < 1 || $maxDelegationDepth > 10) {
            throw new InvalidArgumentException('Invalid role slot maxDelegationDepth for ' . $id);
        }
    }

    public static function fromArray(array $data): self
    {
        $list = static function (mixed $value): array {
            $out = [];
            foreach (is_array($value) ? $value : [] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $out[] = trim($item);
                }
            }
            return array_values(array_unique($out));
        };
        $eligibility = [];
        foreach (is_array($data['eligibility'] ?? null) ? $data['eligibility'] : [] as $condition) {
            $eligibility[] = $condition instanceof PolicyCondition ? $condition : PolicyCondition::fromArray($condition);
        }
        $workspaceScope = $data['workspaceScope'] ?? $data['workspace'] ?? null;
        return new self(
            id: trim((string) ($data['id'] ?? $data['slotId'] ?? '')),
            label: trim((string) ($data['label'] ?? '')),
            objectType: trim((string) ($data['objectType'] ?? $data['appliesTo'] ?? '')),
            allowedPrincipalKinds: $list($data['allowedPrincipalKinds'] ?? ['user']) ?: ['user'],
            minOccupants: (int) ($data['minOccupants'] ?? 1),
            maxOccupants: (int) ($data['maxOccupants'] ?? 1),
            incompatibleWith: $list($data['incompatibleWith'] ?? []),
            decisionRights: $list($data['decisionRights'] ?? []),
            delegable: (bool) ($data['delegable'] ?? false),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            eligibility: $eligibility,
            workspaceScope: is_string($workspaceScope) && trim($workspaceScope) !== '' ? trim($workspaceScope) : null,
            maxDelegationDepth: (int) ($data['maxDelegationDepth'] ?? 1),
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'objectType' => $this->objectType,
            'allowedPrincipalKinds' => $this->allowedPrincipalKinds,
            'minOccupants' => $this->minOccupants,
            'maxOccupants' => $this->maxOccupants,
            'incompatibleWith' => $this->incompatibleWith,
            'decisionRights' => $this->decisionRights,
            'delegable' => $this->delegable,
            'metadata' => $this->metadata,
            'eligibility' => array_map(static fn (PolicyCondition $c): array => $c->toArray(), $this->eligibility),
            'workspaceScope' => $this->workspaceScope,
            'maxDelegationDepth' => $this->maxDelegationDepth,
        ];
    }
}
