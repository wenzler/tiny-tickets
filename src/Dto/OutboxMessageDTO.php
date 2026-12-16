<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A transactional email queued by the notification service. Core only renders
 * and queues messages; a mail agent leases them, delivers them via an account
 * and reports the result. The outbox keeps rendered bodies so delivery can be
 * retried without re-reading the incident.
 */
final class OutboxMessageDTO
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_LEASED = 'leased';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $ticketId,
        public string $ticketNumber,
        public string $kind,
        public string $toEmail,
        public string $toName,
        public ?string $replyTo,
        public string $subject,
        public string $textBody,
        public string $htmlBody,
        public string $status,
        public ?string $transport,
        public ?string $error,
        public int $attempts,
        public string $createdAt,
        public string $updatedAt,
        public ?string $sentAt,
        public ?string $queueId = null,
        public ?string $queueEmail = null,
        public string $messageId = '',
        public ?string $leaseToken = null,
        public ?string $leaseExpiresAt = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['ticketId'] ?? ''),
            (string) ($data['ticketNumber'] ?? ''),
            (string) ($data['kind'] ?? 'update'),
            (string) ($data['toEmail'] ?? ''),
            (string) ($data['toName'] ?? ''),
            isset($data['replyTo']) && $data['replyTo'] !== '' ? (string) $data['replyTo'] : null,
            (string) ($data['subject'] ?? ''),
            (string) ($data['textBody'] ?? ''),
            (string) ($data['htmlBody'] ?? ''),
            (string) ($data['status'] ?? self::STATUS_QUEUED),
            isset($data['transport']) && $data['transport'] !== '' ? (string) $data['transport'] : null,
            isset($data['error']) && $data['error'] !== '' ? (string) $data['error'] : null,
            (int) ($data['attempts'] ?? 0),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            isset($data['sentAt']) && $data['sentAt'] !== '' ? (string) $data['sentAt'] : null,
            isset($data['queueId']) && $data['queueId'] !== '' ? (string) $data['queueId'] : null,
            isset($data['queueEmail']) && $data['queueEmail'] !== '' ? (string) $data['queueEmail'] : null,
            (string) ($data['messageId'] ?? ''),
            isset($data['leaseToken']) && $data['leaseToken'] !== '' ? (string) $data['leaseToken'] : null,
            isset($data['leaseExpiresAt']) && $data['leaseExpiresAt'] !== '' ? (string) $data['leaseExpiresAt'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'ticketId' => $this->ticketId,
            'ticketNumber' => $this->ticketNumber,
            'kind' => $this->kind,
            'toEmail' => $this->toEmail,
            'toName' => $this->toName,
            'replyTo' => $this->replyTo,
            'subject' => $this->subject,
            'textBody' => $this->textBody,
            'htmlBody' => $this->htmlBody,
            'status' => $this->status,
            'transport' => $this->transport,
            'error' => $this->error,
            'attempts' => $this->attempts,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'sentAt' => $this->sentAt,
            'queueId' => $this->queueId,
            'queueEmail' => $this->queueEmail,
            'messageId' => $this->messageId,
            'leaseToken' => $this->leaseToken,
            'leaseExpiresAt' => $this->leaseExpiresAt,
        ];
    }
}
