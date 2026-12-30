<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped network/security-group ACL intent against a platform network. */
final class SkywriterNetworkAclDTO
{
    public const DIRECTIONS = ['ingress', 'egress'];
    public const ACTIONS = ['allow', 'deny'];
    public const PROTOCOLS = ['any', 'tcp', 'udp', 'icmp'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $networkId,
        public string $name,
        public string $direction = 'ingress',
        public string $action = 'allow',
        public string $protocol = 'any',
        public ?string $cidr = null,
        public ?int $portMin = null,
        public ?int $portMax = null,
        public int $priority = 1000,
        public ?string $securityGroup = null,
        public bool $enabled = true,
        public string $description = '',
        public string $providerStatus = 'pending',
        public int $desiredGeneration = 1,
        public int $observedGeneration = 0,
        public ?string $lastObservedAt = null,
        public ?string $lastError = null,
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public ?string $ownerId = null,
        public ?string $ownerTeamId = null,
        /** @var array<int,array<string,mixed>|string> */
        public array $sharedWith = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $direction = strtolower((string) ($data['direction'] ?? 'ingress'));
        $action = strtolower((string) ($data['action'] ?? 'allow'));
        $protocol = strtolower((string) ($data['protocol'] ?? 'any'));
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['networkId'] ?? ''),
            (string) ($data['name'] ?? ''),
            in_array($direction, self::DIRECTIONS, true) ? $direction : 'ingress',
            in_array($action, self::ACTIONS, true) ? $action : 'allow',
            in_array($protocol, self::PROTOCOLS, true) ? $protocol : 'any',
            $nullable('cidr'),
            isset($data['portMin']) && $data['portMin'] !== '' ? max(0, min(65535, (int) $data['portMin'])) : null,
            isset($data['portMax']) && $data['portMax'] !== '' ? max(0, min(65535, (int) $data['portMax'])) : null,
            max(0, min(10000, (int) ($data['priority'] ?? 1000))),
            $nullable('securityGroup'),
            ($data['enabled'] ?? true) !== false,
            (string) ($data['description'] ?? ''),
            (string) ($data['providerStatus'] ?? 'pending'),
            max(1, (int) ($data['desiredGeneration'] ?? 1)),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            $nullable('lastObservedAt'),
            $nullable('lastError'),
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            isset($data['ownerId']) && is_string($data['ownerId']) && trim((string) $data['ownerId']) !== '' ? trim((string) $data['ownerId']) : null,
            isset($data['ownerTeamId']) && is_string($data['ownerTeamId']) && trim((string) $data['ownerTeamId']) !== '' ? trim((string) $data['ownerTeamId']) : null,
            is_array($data['sharedWith'] ?? null) ? array_values($data['sharedWith']) : [],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'networkId' => $this->networkId,
            'name' => $this->name,
            'direction' => $this->direction,
            'action' => $this->action,
            'protocol' => $this->protocol,
            'cidr' => $this->cidr,
            'portMin' => $this->portMin,
            'portMax' => $this->portMax,
            'priority' => $this->priority,
            'securityGroup' => $this->securityGroup,
            'enabled' => $this->enabled,
            'description' => $this->description,
            'providerStatus' => $this->providerStatus,
            'desiredGeneration' => $this->desiredGeneration,
            'observedGeneration' => $this->observedGeneration,
            'lastObservedAt' => $this->lastObservedAt,
            'lastError' => $this->lastError,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'ownerId' => $this->ownerId,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => array_values($this->sharedWith),
        ];
    }
}
