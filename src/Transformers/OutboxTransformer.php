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
        return [
            'id' => $message->id,
            'ticketId' => $message->ticketId,
            'ticketNumber' => $message->ticketNumber,
            'kind' => $message->kind,
            'recipient' => Html::maskEmail($message->toEmail),
            'queueEmail' => $message->queueEmail !== null ? Html::maskEmail($message->queueEmail) : null,
            'subject' => $message->subject,
            'status' => $message->status,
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
