<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Canonical versioned domain event envelope stored for outbound integration
 * consumers and webhook replay.
 */
final class WebhookEventDTO
{
    /**
     * @param array{id:?string,name:?string,type:string} $actor
     * @param array{type:string,id:?string,reference:?string} $entity
     * @param array<string,mixed> $payload safe privacy-scrubbed payload
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $appId,
        public string $type,
        public int $version,
        public string $privacy,
        public string $occurredAt,
        public array $actor,
        public array $entity,
        public array $payload,
        public ?string $correlationId,
        public ?string $idempotencyKey,
        public string $createdAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $actor = is_array($data['actor'] ?? null) ? $data['actor'] : [];
        $entity = is_array($data['entity'] ?? null) ? $data['entity'] : [];
        return new self(
            id: (string) ($data['id'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            appId: (string) ($data['appId'] ?? ''),
            type: (string) ($data['type'] ?? ''),
            version: max(1, (int) ($data['version'] ?? 1)),
            privacy: (string) ($data['privacy'] ?? 'internal'),
            occurredAt: (string) ($data['occurredAt'] ?? ''),
            actor: [
                'id' => isset($actor['id']) && $actor['id'] !== '' ? (string) $actor['id'] : null,
                'name' => isset($actor['name']) && $actor['name'] !== '' ? (string) $actor['name'] : null,
                'type' => (string) ($actor['type'] ?? (($actor['id'] ?? null) !== null ? 'user' : 'system')),
            ],
            entity: [
                'type' => (string) ($entity['type'] ?? ''),
                'id' => isset($entity['id']) && $entity['id'] !== '' ? (string) $entity['id'] : null,
                'reference' => isset($entity['reference']) && $entity['reference'] !== '' ? (string) $entity['reference'] : null,
            ],
            payload: is_array($data['payload'] ?? null) ? $data['payload'] : [],
            correlationId: isset($data['correlationId']) && $data['correlationId'] !== '' ? (string) $data['correlationId'] : null,
            idempotencyKey: isset($data['idempotencyKey']) && $data['idempotencyKey'] !== '' ? (string) $data['idempotencyKey'] : null,
            createdAt: (string) ($data['createdAt'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'appId' => $this->appId,
            'type' => $this->type,
            'version' => $this->version,
            'privacy' => $this->privacy,
            'occurredAt' => $this->occurredAt,
            'actor' => $this->actor,
            'entity' => $this->entity,
            'payload' => $this->payload,
            'correlationId' => $this->correlationId,
            'idempotencyKey' => $this->idempotencyKey,
            'createdAt' => $this->createdAt,
        ];
    }

    /** Delivery envelope: stable schema marker plus the recorded fields. */
    public function envelope(): array
    {
        return ['schema' => 'tiny-tickets.event.v1'] + $this->toArray();
    }
}
