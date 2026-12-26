<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Platform-scoped subnet desired record belonging to a network. */
final class SkywriterSubnetDTO
{
    public const STATUSES = ['planned', 'active', 'maintenance', 'retired'];

    /** @param string[] $dnsServers */
    public function __construct(
        public string $id,
        public string $networkId,
        public string $name,
        public string $cidr,
        public ?string $gateway = null,
        public array $dnsServers = [],
        public ?string $allocationStart = null,
        public ?string $allocationEnd = null,
        public bool $dhcpEnabled = true,
        public string $description = '',
        public string $status = 'active',
        public string $providerStatus = 'pending',
        public int $desiredGeneration = 1,
        public int $observedGeneration = 0,
        public ?string $lastObservedAt = null,
        public ?string $lastError = null,
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'active');
        $dns = [];
        foreach ((is_array($data['dnsServers'] ?? null) ? $data['dnsServers'] : []) as $server) {
            if (is_scalar($server) && trim((string) $server) !== '') {
                $dns[] = trim((string) $server);
            }
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['networkId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['cidr'] ?? ''),
            $nullable('gateway'),
            $dns,
            $nullable('allocationStart'),
            $nullable('allocationEnd'),
            ($data['dhcpEnabled'] ?? true) !== false,
            (string) ($data['description'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'active',
            (string) ($data['providerStatus'] ?? 'pending'),
            max(1, (int) ($data['desiredGeneration'] ?? 1)),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            $nullable('lastObservedAt'),
            $nullable('lastError'),
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'networkId' => $this->networkId,
            'name' => $this->name,
            'cidr' => $this->cidr,
            'gateway' => $this->gateway,
            'dnsServers' => $this->dnsServers,
            'allocationStart' => $this->allocationStart,
            'allocationEnd' => $this->allocationEnd,
            'dhcpEnabled' => $this->dhcpEnabled,
            'description' => $this->description,
            'status' => $this->status,
            'providerStatus' => $this->providerStatus,
            'desiredGeneration' => $this->desiredGeneration,
            'observedGeneration' => $this->observedGeneration,
            'lastObservedAt' => $this->lastObservedAt,
            'lastError' => $this->lastError,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
