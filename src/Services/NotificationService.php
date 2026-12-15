<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\OutboxRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Mail\Mailer;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Builds and delivers GDPR-conscious transactional email notifications for
 * requester-visible updates.
 *
 * Privacy rules enforced here:
 *  - Only the requester receives incident email; no CC/BCC lists are used.
 *  - Internal notes, internal resolution notes, assignee names, priority,
 *    SLA data and other tickets are never included.
 *  - Emails state why they were sent, link to the privacy page and include an
 *    authenticated unsubscribe link for the specific incident.
 *  - No tracking pixels, link rewriting, remote images or marketing content.
 *  - Delivery happens through the outbox so failures are visible and retryable.
 */
final class NotificationService
{
    public function __construct(
        private readonly OutboxRepositoryInterface $outbox,
        private readonly PrivacyService $privacy,
        private readonly Mailer $mailer,
        private readonly ItsmConfig $config,
        private readonly string $baseUrl,
    ) {
    }

    /**
     * Queue and immediately attempt delivery. Returns null when no message was
     * created (requester opted out or the address is missing/invalid).
     *
     * @param array<string, mixed> $context
     */
    public function queue(TicketDTO $ticket, TenantDTO $tenant, string $kind, array $context = []): ?OutboxMessageDTO
    {
        if (!$ticket->requester->notifyRequester) {
            return null;
        }
        if (!Input::isEmail($ticket->requester->email)) {
            return null;
        }

        $composed = $this->compose($ticket, $tenant, $kind, $context);
        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            $base = 'http://localhost';
        }
        $token = $this->privacy->unsubscribeToken($ticket->tenantId, $ticket->id);
        $supportEmail = $tenant->supportEmail ?? 'the service desk';

        $templateVars = [
            'tenantName' => $tenant->name,
            'requesterName' => $this->firstName($ticket->requester->name),
            'headline' => $composed['headline'],
            'intro' => $composed['intro'],
            'ticketNumber' => $ticket->number,
            'ticketTitle' => $ticket->title,
            'statusLabel' => $this->config->statusLabel($ticket->status),
            'comment' => $composed['comment'],
            'supportEmail' => $supportEmail,
            'portalUrl' => $base . '/',
            'privacyUrl' => $base . '/#/privacy',
            'unsubscribeUrl' => $base . '/#/unsubscribe?token=' . rawurlencode($token),
        ];

        $now = Dates::now();
        $message = new OutboxMessageDTO(
            id: Ids::new('msg'),
            tenantId: $ticket->tenantId,
            ticketId: $ticket->id,
            ticketNumber: $ticket->number,
            kind: $kind,
            toEmail: $ticket->requester->email,
            toName: $ticket->requester->name,
            replyTo: $tenant->supportEmail,
            subject: $this->sanitizeSubject($composed['subject']),
            textBody: $this->render('update.text.php', $templateVars),
            htmlBody: $this->render('update.html.php', $templateVars),
            status: OutboxMessageDTO::STATUS_QUEUED,
            transport: null,
            error: null,
            attempts: 0,
            createdAt: $now,
            updatedAt: $now,
            sentAt: null,
        );

        $this->outbox->save($message);
        return $this->dispatch($message);
    }

    /** Attempt (or re-attempt) delivery of an outbox message. */
    public function dispatch(OutboxMessageDTO $message): OutboxMessageDTO
    {
        $message->attempts++;
        $message->updatedAt = Dates::now();
        $result = $this->mailer->send($message);
        $message->transport = $result['transport'];
        if ($result['ok']) {
            $message->status = OutboxMessageDTO::STATUS_SENT;
            $message->sentAt = $message->updatedAt;
            $message->error = null;
        } else {
            $message->status = OutboxMessageDTO::STATUS_FAILED;
            $message->error = mb_substr((string) ($result['error'] ?? 'Delivery failed.'), 0, 300);
        }
        $this->outbox->save($message);
        return $message;
    }

    public function retry(string $tenantId, string $id): OutboxMessageDTO
    {
        $message = $this->outbox->find($tenantId, $id);
        if ($message === null) {
            throw HttpException::notFound('Notification not found.', 'notification_not_found');
        }
        if ($message->status === OutboxMessageDTO::STATUS_SENT) {
            throw HttpException::conflict('This email has already been delivered.', 'already_sent');
        }
        return $this->dispatch($message);
    }

    /**
     * @param array<string, mixed> $context
     * @return array{subject:string, headline:string, intro:string, comment:?string}
     */
    private function compose(TicketDTO $ticket, TenantDTO $tenant, string $kind, array $context): array
    {
        $title = $this->shorten($ticket->title, 90);

        if ($kind === 'created') {
            return [
                'subject' => sprintf('[%s] Incident received: %s', $ticket->number, $title),
                'headline' => 'We received your incident',
                'intro' => sprintf(
                    'Thank you for contacting %s. Your incident has been logged and our team will respond according to its priority.',
                    $tenant->name
                ),
                'comment' => null,
            ];
        }

        if ($kind === 'comment') {
            return [
                'subject' => sprintf('[%s] New reply from %s', $ticket->number, $tenant->name),
                'headline' => 'You have a new reply',
                'intro' => 'A support agent has added a new reply to your incident:',
                'comment' => (string) ($context['commentBody'] ?? ''),
            ];
        }

        // status_changed
        $to = (string) ($context['toStatus'] ?? $ticket->status);
        $reopened = (bool) ($context['reopened'] ?? false);
        $statusLabel = $this->config->statusLabel($to);
        $intro = match (true) {
            $reopened => 'Your incident has been reopened and our team is working on it again.',
            $to === 'assigned' => 'Your incident has been routed to a support team and is being picked up.',
            $to === 'in_progress' => 'A support agent is now working on your incident.',
            $to === 'on_hold' => 'Your incident is on hold while we wait for more information or action. The resolution clock is paused.',
            $to === 'resolved' => 'Your incident has been marked as resolved. If the issue returns, contact the service desk and we can reopen it.',
            $to === 'closed' => 'Your incident has been closed. If the issue returns, contact the service desk and we can reopen it.',
            $to === 'cancelled' => 'Your incident has been cancelled. If this was unexpected, please contact the service desk.',
            default => sprintf('The status of your incident is now %s.', $statusLabel),
        };

        return [
            'subject' => sprintf('[%s] Update: %s', $ticket->number, $reopened ? 'Reopened' : $statusLabel),
            'headline' => 'Your incident has been updated',
            'intro' => $intro,
            'comment' => null,
        ];
    }

    private function firstName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return 'there';
        }
        $parts = preg_split('/\s+/', $name) ?: [];
        return $parts[0] !== '' ? $parts[0] : 'there';
    }

    private function shorten(string $value, int $max): string
    {
        $value = trim(preg_replace('/[\r\n]+/', ' ', $value) ?? '');
        if (mb_strlen($value) <= $max) {
            return $value;
        }
        return rtrim(mb_substr($value, 0, $max - 1)) . '…';
    }

    private function sanitizeSubject(string $subject): string
    {
        return trim(preg_replace('/[\r\n\t]+/', ' ', $subject) ?? '');
    }

    /** @param array<string, mixed> $vars */
    private function render(string $template, array $vars): string
    {
        $path = __DIR__ . '/../Mail/templates/' . $template;
        if (!is_file($path)) {
            throw new \RuntimeException('Email template not found: ' . $template);
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            require $path;
        } finally {
            $output = (string) ob_get_clean();
        }
        return $output;
    }
}
