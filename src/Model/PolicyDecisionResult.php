<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Evaluation result shape shared by method enforcement, effective access and caching. */
final class PolicyDecisionResult
{
    /** @param PolicyObligation[] $obligations @param DependencyDefinition[] $dependencies */
    public function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
        public readonly array $obligations = [],
        public readonly array $dependencies = [],
        public readonly ?string $policyVersion = null,
        public readonly ?string $rolePackVersion = null,
        public readonly ?string $contextFingerprint = null,
        public readonly array $metadata = [],
        public readonly array $explanation = [],
    ) {
        foreach ($obligations as $obligation) {
            if (!$obligation instanceof PolicyObligation) {
                throw new InvalidArgumentException('PolicyDecisionResult obligations must be PolicyObligation instances.');
            }
        }
        foreach ($dependencies as $dependency) {
            if (!$dependency instanceof DependencyDefinition) {
                throw new InvalidArgumentException('PolicyDecisionResult dependencies must be DependencyDefinition instances.');
            }
        }
    }

    public static function fromArray(array $data): self
    {
        $obligations = [];
        foreach (is_array($data['obligations'] ?? null) ? $data['obligations'] : [] as $item) {
            $obligations[] = $item instanceof PolicyObligation ? $item : PolicyObligation::fromArray($item);
        }
        $dependencies = [];
        foreach (is_array($data['dependencies'] ?? null) ? $data['dependencies'] : [] as $item) {
            $dependencies[] = $item instanceof DependencyDefinition ? $item : DependencyDefinition::fromArray($item);
        }
        return new self(
            allowed: (bool) ($data['allowed'] ?? false),
            reason: trim((string) ($data['reason'] ?? 'denied_default')),
            obligations: $obligations,
            dependencies: $dependencies,
            policyVersion: isset($data['policyVersion']) && is_scalar($data['policyVersion']) ? (string) $data['policyVersion'] : null,
            rolePackVersion: isset($data['rolePackVersion']) && is_scalar($data['rolePackVersion']) ? (string) $data['rolePackVersion'] : null,
            contextFingerprint: isset($data['contextFingerprint']) && is_string($data['contextFingerprint']) ? $data['contextFingerprint'] : null,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            explanation: is_array($data['explanation'] ?? null) ? $data['explanation'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed,
            'reason' => $this->reason,
            'obligations' => array_map(static fn (PolicyObligation $o): array => $o->toArray(), $this->obligations),
            'dependencies' => array_map(static fn (DependencyDefinition $d): array => $d->toArray(), $this->dependencies),
            'policyVersion' => $this->policyVersion,
            'rolePackVersion' => $this->rolePackVersion,
            'contextFingerprint' => $this->contextFingerprint,
            'metadata' => $this->metadata,
            'explanation' => $this->explanation,
        ];
    }
}
