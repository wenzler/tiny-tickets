<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Support\Html;

/**
 * Admin-facing view of the email outbox. Recipient addresses are masked and
 * rendered bodies are never returned by list endpoints.
 */
final class OutboxTransformer
{
    /** @return array<string, mixed> */
    public function toApi(OutboxMessageDTO $message): array
    {
        $kindLabels = [
            'created' => 'Incident received (customer)',
            'status_changed' => 'Status update (customer)',
            'comment' => 'Reply via email (customer)',
            'agent_created' => 'New incident (staff)',
            'agent_update' => 'Incident update (staff)',
        ];
        $statusColors = [
            OutboxMessageDTO::STATUS_QUEUED => 'secondary',
            OutboxMessageDTO::STATUS_LEASED => 'info',
            OutboxMessageDTO::STATUS_SENT => 'success',
            OutboxMessageDTO::STATUS_FAILED => 'danger',
        ];

        return [
            'id' => $message->id,
            'ticketId' => $message->ticketId,
            'ticketNumber' => $message->ticketNumber,
            'kind' => $message->kind,
            'kindLabel' => $kindLabels[$message->kind] ?? ucfirst(str_replace('_', ' ', $message->kind)),
            'recipient' => Html::maskEmail($message->toEmail),
            'queueEmail' => $message->queueEmail !== null ? Html::maskEmail($message->queueEmail) : null,
            'subject' => $message->subject,
            'status' => $message->status,
            'statusLabel' => ucfirst($message->status),
            'statusColor' => $statusColors[$message->status] ?? 'secondary',
            'transport' => $message->transport,
            'error' => $message->error,
            'attempts' => $message->attempts,
            'canRetry' => $message->status !== OutboxMessageDTO::STATUS_SENT,
            'createdAt' => $message->createdAt,
            'sentAt' => $message->sentAt,
            'updatedAt' => $message->updatedAt,
        ];
    }
}
