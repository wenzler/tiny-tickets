<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Plain-text Sale Sail CRM email message. HTML bodies are never stored; inbound
 * HTML mail is normalised to text before persistence.
 */
final class SaleSailMailMessageDTO
{
    public const STATUSES = ['draft', 'pending_approval', 'changes_requested', 'approved', 'queued', 'leased', 'sent', 'failed', 'received'];
    public const DIRECTIONS = ['outbound', 'inbound'];

    /**
     * @param string[] $toEmails
     * @param string[] $ccEmails
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $threadId,
        public ?string $accountId,
        public string $accountEmail,
        public string $direction,
        public string $status,
        public string $fromEmail,
        public string $fromName,
        public array $toEmails,
        public array $ccEmails,
        public string $subject,
        public string $bodyText,
        public string $messageId,
        public string $inReplyTo,
        public string $references,
        public ?string $ownerId,
        public string $source,
        public ?string $error,
        public ?string $transport,
        public int $attempts,
        public ?string $leaseToken,
        public ?string $leaseExpiresAt,
        public ?string $sentAt,
        public ?string $receivedAt,
        public string $createdAt,
        public string $updatedAt,
        public ?string $submittedById = null,
        public ?string $submittedAt = null,
        public ?string $decidedById = null,
        public ?string $decidedAt = null,
        public string $decisionNote = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $n = static fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        $list = static fn (mixed $value): array => is_array($value)
            ? array_values(array_filter(array_map(static fn ($email): string => strtolower(trim((string) $email)), $value), static fn (string $email): bool => $email !== ''))
            : [];
        $direction = (string) ($data['direction'] ?? 'outbound');
        $status = (string) ($data['status'] ?? 'draft');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['threadId'] ?? ''),
            $n('accountId'),
            strtolower(trim((string) ($data['accountEmail'] ?? ''))),
            in_array($direction, self::DIRECTIONS, true) ? $direction : 'outbound',
            in_array($status, self::STATUSES, true) ? $status : 'draft',
            strtolower(trim((string) ($data['fromEmail'] ?? ''))),
            (string) ($data['fromName'] ?? ''),
            $list($data['toEmails'] ?? []),
            $list($data['ccEmails'] ?? []),
            (string) ($data['subject'] ?? ''),
            (string) ($data['bodyText'] ?? ''),
            trim((string) ($data['messageId'] ?? '')),
            trim((string) ($data['inReplyTo'] ?? '')),
            trim((string) ($data['references'] ?? '')),
            $n('ownerId'),
            (string) ($data['source'] ?? 'manual'),
            $n('error'),
            $n('transport'),
            max(0, (int) ($data['attempts'] ?? 0)),
            $n('leaseToken'),
            $n('leaseExpiresAt'),
            $n('sentAt'),
            $n('receivedAt'),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            $n('submittedById'),
            $n('submittedAt'),
            $n('decidedById'),
            $n('decidedAt'),
            (string) ($data['decisionNote'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'threadId' => $this->threadId,
            'accountId' => $this->accountId,
            'accountEmail' => $this->accountEmail,
            'direction' => $this->direction,
            'status' => $this->status,
            'fromEmail' => $this->fromEmail,
            'fromName' => $this->fromName,
            'toEmails' => $this->toEmails,
            'ccEmails' => $this->ccEmails,
            'subject' => $this->subject,
            'bodyText' => $this->bodyText,
            'messageId' => $this->messageId,
            'inReplyTo' => $this->inReplyTo,
            'references' => $this->references,
            'ownerId' => $this->ownerId,
            'source' => $this->source,
            'error' => $this->error,
            'transport' => $this->transport,
            'attempts' => $this->attempts,
            'leaseToken' => $this->leaseToken,
            'leaseExpiresAt' => $this->leaseExpiresAt,
            'sentAt' => $this->sentAt,
            'receivedAt' => $this->receivedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'submittedById' => $this->submittedById,
            'submittedAt' => $this->submittedAt,
            'decidedById' => $this->decidedById,
            'decidedAt' => $this->decidedAt,
            'decisionNote' => $this->decisionNote,
        ];
    }
}
