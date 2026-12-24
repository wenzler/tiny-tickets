<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Tenant-scoped outbound webhook subscription. The signing secret is stored
 * encrypted and never included in public projections or tenant exports.
 */
final class WebhookSubscriptionDTO
{
    /**
     * @param string[] $eventTypes selected event types; ['*'] means all events
     * @param array<string,string> $headers optional whitelisted custom headers
     * @param array<string,mixed>|null $lastDelivery summary of the latest delivery
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $url,
        public string $secretEncrypted,
        public array $eventTypes,
        public bool $active,
        public array $headers,
        public string $description,
        public ?array $lastDelivery,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $headers = [];
        foreach (($data['headers'] ?? []) as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $headers[$key] = $value;
            }
        }
        $lastDelivery = is_array($data['lastDelivery'] ?? null) ? $data['lastDelivery'] : null;
        return new self(
            id: (string) ($data['id'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            url: (string) ($data['url'] ?? ''),
            secretEncrypted: (string) ($data['secretEncrypted'] ?? ''),
            eventTypes: array_values(array_map('strval', is_array($data['eventTypes'] ?? null) ? $data['eventTypes'] : [])),
            active: (bool) ($data['active'] ?? true),
            headers: $headers,
            description: (string) ($data['description'] ?? ''),
            lastDelivery: $lastDelivery,
            createdAt: (string) ($data['createdAt'] ?? ''),
            updatedAt: (string) ($data['updatedAt'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'url' => $this->url,
            'secretEncrypted' => $this->secretEncrypted,
            'eventTypes' => $this->eventTypes,
            'active' => $this->active,
            'headers' => $this->headers,
            'description' => $this->description,
            'lastDelivery' => $this->lastDelivery,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }

    /** Public API projection: signing secret and ciphertext are never returned. */
    public function toPublic(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'eventTypes' => $this->eventTypes,
            'active' => $this->active,
            'headers' => $this->headers,
            'description' => $this->description,
            'hasSecret' => $this->secretEncrypted !== '',
            'secretMasked' => $this->secretEncrypted !== '' ? '********' : null,
            'lastDelivery' => $this->lastDelivery,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
