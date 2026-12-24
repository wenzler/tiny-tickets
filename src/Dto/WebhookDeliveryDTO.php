<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Webhook delivery log record. Attempts are executed by the durable job worker;
 * this record tracks the externally visible delivery state without storing
 * signing secrets or response bodies.
 */
final class WebhookDeliveryDTO
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_RETRYING = 'retrying';
    public const STATUS_FAILED = 'failed';
    public const STATUS_DEAD_LETTER = 'dead_letter';

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $subscriptionId,
        public string $eventId,
        public string $eventType,
        public string $url,
        public string $status,
        public int $attempts,
        public int $generation,
        public ?int $lastStatusCode,
        public ?string $lastError,
        public ?string $lastAttemptAt,
        public ?string $deliveredAt,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            subscriptionId: (string) ($data['subscriptionId'] ?? ''),
            eventId: (string) ($data['eventId'] ?? ''),
            eventType: (string) ($data['eventType'] ?? ''),
            url: (string) ($data['url'] ?? ''),
            status: (string) ($data['status'] ?? self::STATUS_QUEUED),
            attempts: max(0, (int) ($data['attempts'] ?? 0)),
            generation: max(1, (int) ($data['generation'] ?? 1)),
            lastStatusCode: isset($data['lastStatusCode']) && $data['lastStatusCode'] !== null ? (int) $data['lastStatusCode'] : null,
            lastError: isset($data['lastError']) && $data['lastError'] !== '' ? (string) $data['lastError'] : null,
            lastAttemptAt: isset($data['lastAttemptAt']) && $data['lastAttemptAt'] !== '' ? (string) $data['lastAttemptAt'] : null,
            deliveredAt: isset($data['deliveredAt']) && $data['deliveredAt'] !== '' ? (string) $data['deliveredAt'] : null,
            createdAt: (string) ($data['createdAt'] ?? ''),
            updatedAt: (string) ($data['updatedAt'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'subscriptionId' => $this->subscriptionId,
            'eventId' => $this->eventId,
            'eventType' => $this->eventType,
            'url' => $this->url,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'generation' => $this->generation,
            'lastStatusCode' => $this->lastStatusCode,
            'lastError' => $this->lastError,
            'lastAttemptAt' => $this->lastAttemptAt,
            'deliveredAt' => $this->deliveredAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }

    /** Public API projection (URL may be shown to tenant administrators only). */
    public function toPublic(): array
    {
        return [
            'id' => $this->id,
            'subscriptionId' => $this->subscriptionId,
            'eventId' => $this->eventId,
            'eventType' => $this->eventType,
            'url' => $this->url,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'generation' => $this->generation,
            'lastStatusCode' => $this->lastStatusCode,
            'lastError' => $this->lastError,
            'lastAttemptAt' => $this->lastAttemptAt,
            'deliveredAt' => $this->deliveredAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
