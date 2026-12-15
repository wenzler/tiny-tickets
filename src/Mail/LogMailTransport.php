<?php

declare(strict_types=1);

namespace TinyTickets\Mail;

use TinyTickets\Contracts\MailTransportInterface;
use TinyTickets\Data\Json\JsonFileStore;
use TinyTickets\Dto\OutboxMessageDTO;

/**
 * Development transport: writes each email to data/mail.log as one JSON line.
 * It never contacts a network service, which makes local testing safe and
 * deterministic. The outbox still records the message as sent via "log".
 */
final class LogMailTransport implements MailTransportInterface
{
    public function __construct(
        private readonly JsonFileStore $store,
        private readonly string $logFile = 'mail.log',
    ) {
    }

    public function send(OutboxMessageDTO $message, array $from): array
    {
        try {
            $line = json_encode([
                'loggedAt' => gmdate('c'),
                'transport' => 'log',
                'from' => $from['fromEmail'],
                'replyTo' => $message->replyTo,
                'to' => $message->toEmail,
                'toName' => $message->toName,
                'subject' => $message->subject,
                'text' => $message->textBody,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->store->appendLine($this->logFile, $line);
            return ['ok' => true, 'transport' => 'log', 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'transport' => 'log', 'error' => $e->getMessage()];
        }
    }
}
