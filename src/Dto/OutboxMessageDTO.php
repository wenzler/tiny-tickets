<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A transactional email queued by the notification service. The outbox keeps
 * the rendered bodies so that delivery can be retried without re-reading the
 * incident. Bodies contain only the minimum information needed for the update.
 */
final class OutboxMessageDTO
{
    public const STATUS_QUEUED = 'queued';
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
        ];
    }
}
