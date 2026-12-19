<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Idempotent near-breach/breach escalation log entry for an SLA clock. */
final class SlaAlertDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $entityType,
        public string $entityId,
        public string $reference,
        public string $clock,
        public string $threshold,
        public array $details,
        public ?string $outboxMessageId,
        public string $triggeredAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['entityType'] ?? 'ticket'),
            (string) ($data['entityId'] ?? ''),
            (string) ($data['reference'] ?? ''),
            (string) ($data['clock'] ?? 'resolution'),
            (string) ($data['threshold'] ?? 'breach'),
            is_array($data['details'] ?? null) ? $data['details'] : [],
            isset($data['outboxMessageId']) && $data['outboxMessageId'] !== '' ? (string) $data['outboxMessageId'] : null,
            (string) ($data['triggeredAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'entityType' => $this->entityType,
            'entityId' => $this->entityId,
            'reference' => $this->reference,
            'clock' => $this->clock,
            'threshold' => $this->threshold,
            'details' => $this->details,
            'outboxMessageId' => $this->outboxMessageId,
            'triggeredAt' => $this->triggeredAt,
        ];
    }

    public function key(): string
    {
        return $this->entityType . ':' . $this->entityId . ':' . $this->clock . ':' . $this->threshold;
    }
}
