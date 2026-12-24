<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\OutboxRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Builds and queues transactional email notifications for requester-visible
 * updates and internal staff notifications. Core never talks SMTP/IMAP: it
 * renders a message, selects the tenant mail queue and stores it in the
 * outbox for a mail agent to lease and deliver.
 *
 * Privacy rules for customer mail:
 *  - only the requester receives incident email; no CC/BCC lists are used;
 *  - internal notes, resolution notes, assignee names, priority/SLA data and
 *    other incidents are never included;
 *  - customer messages are only emailed when explicitly marked as via email;
 *  - all mail is no-reply and contains a generic pointer to the incident.
 */
final class NotificationService
{
    public function __construct(
        private readonly OutboxRepositoryInterface $outbox,
        private readonly PrivacyService $privacy,
        private readonly TicketRepositoryInterface $tickets,
        private readonly MailQueueRepositoryInterface $queues,
        private readonly ItsmConfig $config,
        private readonly string $baseUrl,
        private readonly ?NotificationSettingsService $settings = null,
    ) {
    }

    /**
     * Queue a notification. Returns null when no message should be created
     * (requester opted out, missing/invalid recipient, or no queue).
     *
     * @param array<string, mixed> $context
     */
    public function queue(TicketDTO $ticket, TenantDTO $tenant, string $kind, array $context = []): ?OutboxMessageDTO
    {
        $isAgent = str_starts_with($kind, 'agent_');
        if ($isAgent) {
            $toEmail = strtolower(trim((string) ($context['recipientEmail'] ?? '')));
            $toName = trim((string) ($context['recipientName'] ?? ''));
            if (!Input::isEmail($toEmail) || $toEmail === '') {
                return null;
            }
        } else {
            if (!$ticket->requester->notifyRequester) {
                return null;
            }
            $toEmail = strtolower(trim($ticket->requester->email));
            $toName = $ticket->requester->name;
            if (!Input::isEmail($toEmail)) {
                return null;
            }
        }

        if ($this->privacy->isRestrictedEmail($ticket->tenantId, $toEmail)
            || (!$isAgent && $ticket->requester->processingRestricted)) {
            return null;
        }
        $queue = $this->resolveQueue($tenant, $ticket->groupId);
        if (!$queue->enabled || !Input::isEmail($queue->email)) {
            return null;
        }

        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            $base = 'http://localhost';
        }
        $supportEmail = $tenant->supportEmail ?? 'the service desk';
        $composed = $this->compose($ticket, $tenant, $kind, $context);

        $feedbackUrl = '';
        if (is_string($context['feedbackToken'] ?? null) && $context['feedbackToken'] !== '') {
            $feedbackUrl = $base . '/#/feedback?token=' . rawurlencode((string) $context['feedbackToken']);
        }
        if ($isAgent) {
            $templateVars = [
                'tenantName' => $tenant->name,
                'headline' => $composed['headline'],
                'intro' => $composed['intro'],
                'ticketNumber' => $ticket->number,
                'ticketTitle' => $ticket->title,
                'statusLabel' => $this->config->statusLabel($ticket->status),
                'priorityLabel' => $this->config->priorityLabel($ticket->priority),
                'portalUrl' => $base . '/#/tickets/' . rawurlencode($ticket->id),
                'privacyUrl' => $base . '/#/privacy',
            ];
            $textBody = $this->render('agent.text.php', $templateVars);
            $htmlBody = $this->render('agent.html.php', $templateVars);
        } else {
            $token = $this->privacy->unsubscribeToken($ticket->tenantId, $ticket->id);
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
                'feedbackUrl' => $feedbackUrl,
            ];
            $textBody = $this->render('update.text.php', $templateVars);
            $htmlBody = $this->render('update.html.php', $templateVars);
        }

        $domain = substr(strrchr($queue->email, '@') ?: '@tiny-tickets.local', 1);
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        $now = Dates::now();
        $message = new OutboxMessageDTO(
            id: Ids::new('msg'),
            tenantId: $ticket->tenantId,
            ticketId: $ticket->id,
            ticketNumber: $ticket->number,
            kind: $kind,
            toEmail: $toEmail,
            toName: $toName,
            replyTo: null,
            subject: $this->sanitizeSubject($composed['subject']),
            textBody: $textBody,
            htmlBody: $htmlBody,
            status: OutboxMessageDTO::STATUS_QUEUED,
            transport: null,
            error: null,
            attempts: 0,
            createdAt: $now,
            updatedAt: $now,
            sentAt: null,
            queueId: $queue->id,
            queueEmail: $queue->email,
            messageId: $messageId,
            leaseToken: null,
            leaseExpiresAt: null,
        );

        $this->outbox->save($message);
        return $message;
    }

    /**
     * Queue a generic tenant-scoped transactional email (scheduled report,
     * password reset/invite, account notice) through the configured mail
     * queue. Delivery still belongs to the mail agent.
     */
    public function queueTransactionalEmail(
        TenantDTO $tenant,
        string $toEmail,
        string $toName,
        string $kind,
        string $subject,
        string $textBody,
        string $htmlBody,
        ?string $groupId = null,
        ?string $reference = null,
    ): ?OutboxMessageDTO {
        $toEmail = strtolower(trim($toEmail));
        if (!Input::isEmail($toEmail)) {
            return null;
        }
        if ($this->privacy->isRestrictedEmail($tenant->id, $toEmail)) {
            return null;
        }
        $queue = $this->resolveQueue($tenant, $groupId);
        if (!$queue->enabled || !$queue->outboundEnabled || !Input::isEmail($queue->email)) {
            return null;
        }
        $domain = substr(strrchr($queue->email, '@') ?: '@tiny-tickets.local', 1);
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        $now = Dates::now();
        $message = new OutboxMessageDTO(
            id: Ids::new('msg'),
            tenantId: $tenant->id,
            ticketId: '',
            ticketNumber: $reference ?? '',
            kind: $kind,
            toEmail: $toEmail,
            toName: trim($toName),
            replyTo: null,
            subject: $this->sanitizeSubject($subject),
            textBody: $textBody,
            htmlBody: $htmlBody,
            status: OutboxMessageDTO::STATUS_QUEUED,
            transport: null,
            error: null,
            attempts: 0,
            createdAt: $now,
            updatedAt: $now,
            sentAt: null,
            queueId: $queue->id,
            queueEmail: $queue->email,
            messageId: $messageId,
            leaseToken: null,
            leaseExpiresAt: null,
        );
        $this->outbox->save($message);
        return $message;
    }

    /**
     * Queue a transactional update for a Work Plaza service request (e.g. a
     * manager approval/rejection decision). Core still only renders into the
     * outbox; delivery remains the mail agent's job.
     */
    public function queueServiceRequestUpdate(TenantDTO $tenant, ServiceRequestDTO $request, string $kind, string $headline, string $intro, ?string $comment = null, string $statusLabel = ''): ?OutboxMessageDTO
    {
        $toEmail = strtolower(trim($request->requesterEmail));
        if (!Input::isEmail($toEmail)) {
            return null;
        }
        if ($this->privacy->isRestrictedEmail($tenant->id, $toEmail)) {
            return null;
        }
        $queue = $this->resolveQueue($tenant, $request->supportGroupId);
        if (!$queue->enabled || !Input::isEmail($queue->email)) {
            return null;
        }
        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            $base = 'http://localhost';
        }
        $status = $statusLabel !== '' ? $statusLabel : ucfirst(str_replace('_', ' ', $request->status));
        $vars = [
            'tenantName' => $tenant->name,
            'requesterName' => $this->firstName($request->requesterName),
            'headline' => $headline,
            'intro' => $intro,
            'requestReference' => $request->reference,
            'requestTitle' => $request->title,
            'statusLabel' => $status,
            'comment' => $comment !== null && trim($comment) !== '' ? trim($comment) : null,
            'portalUrl' => $base . '/#/plaza?tab=requests',
            'privacyUrl' => $base . '/#/privacy',
        ];
        $textBody = $this->render('service_request.text.php', $vars);
        $htmlBody = $this->render('service_request.html.php', $vars);
        $domain = substr(strrchr($queue->email, '@') ?: '@tiny-tickets.local', 1);
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        $now = Dates::now();
        $message = new OutboxMessageDTO(
            id: Ids::new('msg'),
            tenantId: $tenant->id,
            ticketId: $request->id,
            ticketNumber: $request->reference,
            kind: $kind,
            toEmail: $toEmail,
            toName: $request->requesterName,
            replyTo: null,
            subject: $this->sanitizeSubject(sprintf('[%s] %s', $request->reference, $headline)),
            textBody: $textBody,
            htmlBody: $htmlBody,
            status: OutboxMessageDTO::STATUS_QUEUED,
            transport: null,
            error: null,
            attempts: 0,
            createdAt: $now,
            updatedAt: $now,
            sentAt: null,
            queueId: $queue->id,
            queueEmail: $queue->email,
            messageId: $messageId,
            leaseToken: null,
            leaseExpiresAt: null,
        );
        $this->outbox->save($message);
        return $message;
    }

    /**
     * Queue a privacy-minimal staff SLA near-breach/breach pointer to the
     * outbox. Core never sends SMTP directly; delivery stays with mail agents.
     */
    public function queueSlaAlert(
        TenantDTO $tenant,
        string $entityType,
        string $entityId,
        string $reference,
        string $kind,
        string $headline,
        string $intro,
        string $toEmail,
        string $toName,
        ?string $groupId = null
    ): ?OutboxMessageDTO {
        $toEmail = strtolower(trim($toEmail));
        if (!Input::isEmail($toEmail)) {
            return null;
        }
        if ($this->privacy->isRestrictedEmail($tenant->id, $toEmail)) {
            return null;
        }
        $queue = $this->resolveQueue($tenant, $groupId);
        if (!$queue->enabled || !Input::isEmail($queue->email)) {
            return null;
        }
        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            $base = 'http://localhost';
        }
        $label = match ($entityType) {
            'service_request' => 'Service request',
            'change' => 'Change',
            default => 'Incident',
        };
        $vars = [
            'tenantName' => $tenant->name,
            'recipientName' => $toName !== '' ? $toName : 'team',
            'headline' => $headline,
            'intro' => $intro,
            'entityLabel' => $label,
            'reference' => $reference,
            'portalUrl' => $base . '/#/',
            'privacyUrl' => $base . '/#/privacy',
        ];
        $textBody = $this->render('sla_alert.text.php', $vars);
        $htmlBody = $this->render('sla_alert.html.php', $vars);
        $domain = substr(strrchr($queue->email, '@') ?: '@tiny-tickets.local', 1);
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        $now = Dates::now();
        $message = new OutboxMessageDTO(
            id: Ids::new('msg'),
            tenantId: $tenant->id,
            ticketId: $entityId,
            ticketNumber: $reference,
            kind: $kind,
            toEmail: $toEmail,
            toName: $toName,
            replyTo: null,
            subject: $this->sanitizeSubject(sprintf('[%s] %s', $reference, $headline)),
            textBody: $textBody,
            htmlBody: $htmlBody,
            status: OutboxMessageDTO::STATUS_QUEUED,
            transport: null,
            error: null,
            attempts: 0,
            createdAt: $now,
            updatedAt: $now,
            sentAt: null,
            queueId: $queue->id,
            queueEmail: $queue->email,
            messageId: $messageId,
            leaseToken: null,
            leaseExpiresAt: null,
        );
        $this->outbox->save($message);
        return $message;
    }

    /** Requeue a failed or queued message for agent delivery. */
    /**
     * Queue a privacy-safe data-subject request email (generic reference and
     * link only; legal privacy correspondence is not suppressed by a service
     * update restriction). No internal handler notes or export data are sent.
     */
    public function queuePrivacyMessage(
        TenantDTO $tenant,
        string $toEmail,
        string $toName,
        string $kind,
        string $reference,
        string $headline,
        string $intro,
        string $linkUrl = '',
        string $linkLabel = 'View privacy request',
    ): ?OutboxMessageDTO {
        $toEmail = strtolower(trim($toEmail));
        if (!Input::isEmail($toEmail)) {
            return null;
        }
        $queue = $this->resolveQueue($tenant, null);
        if (!$queue->enabled || !Input::isEmail($queue->email)) {
            return null;
        }
        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            $base = 'http://localhost';
        }
        $supportEmail = $tenant->supportEmail ?? 'the service desk';
        $privacyUrl = $base . '/#/privacy?tenant=' . rawurlencode($tenant->slug);
        $lines = [];
        $lines[] = sprintf('%s - privacy request %s', $tenant->name, $reference);
        $lines[] = '';
        $lines[] = $headline;
        $lines[] = $intro;
        if ($linkUrl !== '') {
            $lines[] = '';
            $lines[] = $linkLabel . ': ' . $linkUrl;
        }
        $lines[] = '';
        $lines[] = 'Privacy information: ' . $privacyUrl;
        $lines[] = 'Questions: ' . $supportEmail;
        $textBody = implode("\n", $lines) . "\n";
        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $htmlBody = '<p>' . $esc($headline) . '</p><p>' . $esc($intro) . '</p>'
            . ($linkUrl !== '' ? '<p><a href="' . $esc($linkUrl) . '">' . $esc($linkLabel) . '</a></p>' : '')
            . '<p><small>Reference: ' . $esc($reference) . ' - <a href="' . $esc($privacyUrl) . '">Privacy information</a> - ' . $esc($supportEmail) . '</small></p>';
        $domain = substr(strrchr($queue->email, '@') ?: '@tiny-tickets.local', 1);
        $now = Dates::now();
        $message = new OutboxMessageDTO(
            id: Ids::new('msg'),
            tenantId: $tenant->id,
            ticketId: '',
            ticketNumber: $reference,
            kind: $kind,
            toEmail: $toEmail,
            toName: $toName,
            replyTo: null,
            subject: $this->sanitizeSubject(sprintf('[%s] %s', $tenant->name, $headline)),
            textBody: $textBody,
            htmlBody: $htmlBody,
            status: OutboxMessageDTO::STATUS_QUEUED,
            transport: null,
            error: null,
            attempts: 0,
            createdAt: $now,
            updatedAt: $now,
            sentAt: null,
            queueId: $queue->id,
            queueEmail: $queue->email,
            messageId: '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            leaseToken: null,
            leaseExpiresAt: null,
        );
        $this->outbox->save($message);
        return $message;
    }

    /**
     * Queue a governance workflow reminder/escalation (generic reference,
     * due date and link only; no assessment answers or evidence content).
     */
    public function queueGovernanceMessage(
        TenantDTO $tenant,
        string $toEmail,
        string $toName,
        string $kind,
        string $reference,
        string $headline,
        string $intro,
        string $linkPath = '/governance/compliance',
        string $linkLabel = 'Open governance',
    ): ?OutboxMessageDTO {
        $toEmail = strtolower(trim($toEmail));
        if (!Input::isEmail($toEmail)) {
            return null;
        }
        $queue = $this->resolveQueue($tenant, null);
        if (!$queue->enabled || !Input::isEmail($queue->email)) {
            return null;
        }
        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            $base = 'http://localhost';
        }
        $linkUrl = $base . '/#' . '/' . ltrim($linkPath, '/');
        $supportEmail = $tenant->supportEmail ?? 'the service desk';
        $lines = [];
        $lines[] = sprintf('%s - governance', $tenant->name);
        $lines[] = '';
        $lines[] = $headline;
        $lines[] = $intro;
        $lines[] = '';
        $lines[] = $linkLabel . ': ' . $linkUrl;
        $lines[] = 'Reference: ' . $reference;
        $lines[] = 'Questions: ' . $supportEmail;
        $textBody = implode("\n", $lines) . "\n";
        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $htmlBody = '<p>' . $esc($headline) . '</p><p>' . $esc($intro) . '</p>'
            . '<p><a href="' . $esc($linkUrl) . '">' . $esc($linkLabel) . '</a></p>'
            . '<p><small>Reference: ' . $esc($reference) . ' - ' . $esc($supportEmail) . '</small></p>';
        $domain = substr(strrchr($queue->email, '@') ?: '@tiny-tickets.local', 1);
        $now = Dates::now();
        $message = new OutboxMessageDTO(
            id: Ids::new('msg'),
            tenantId: $tenant->id,
            ticketId: '',
            ticketNumber: $reference,
            kind: $kind,
            toEmail: $toEmail,
            toName: $toName,
            replyTo: null,
            subject: $this->sanitizeSubject(sprintf('[%s] %s', $tenant->name, $headline)),
            textBody: $textBody,
            htmlBody: $htmlBody,
            status: OutboxMessageDTO::STATUS_QUEUED,
            transport: null,
            error: null,
            attempts: 0,
            createdAt: $now,
            updatedAt: $now,
            sentAt: null,
            queueId: $queue->id,
            queueEmail: $queue->email,
            messageId: '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            leaseToken: null,
            leaseExpiresAt: null,
        );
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
        $message->status = OutboxMessageDTO::STATUS_QUEUED;
        $message->leaseToken = null;
        $message->leaseExpiresAt = null;
        $message->error = null;
        $message->transport = null;
        $message->updatedAt = Dates::now();
        $this->outbox->save($message);
        return $message;
    }

    private function resolveQueue(TenantDTO $tenant, ?string $groupId = null): MailQueueDTO
    {
        $existing = $this->queues->forTenant($tenant->id);
        $byId = [];
        foreach ($existing as $queue) {
            $byId[$queue->id] = $queue;
        }
        $usable = static fn (?MailQueueDTO $q): bool => $q !== null && $q->enabled && $q->outboundEnabled;
        if ($this->settings !== null) {
            $binding = $this->settings->groupBinding($tenant->id, $groupId);
            if ($binding !== null && $binding['mailAccountId'] !== null && $usable($byId[$binding['mailAccountId']] ?? null)) {
                return $byId[$binding['mailAccountId']];
            }
            $defaultId = $this->settings->defaultAccountId($tenant->id);
            if ($defaultId !== null && $usable($byId[$defaultId] ?? null)) {
                return $byId[$defaultId];
            }
        }
        foreach ($existing as $queue) {
            if ($queue->isDefault && $usable($queue)) {
                return $queue;
            }
        }
        foreach ($existing as $queue) {
            if ($usable($queue)) {
                return $queue;
            }
        }
        foreach ($existing as $queue) {
            if ($queue->enabled) {
                return $queue;
            }
        }
        if ($existing !== []) {
            return $existing[0];
        }
        $email = 'no-reply@' . ($tenant->slug !== '' ? $tenant->slug : 'tenant') . '.example';
        $now = Dates::now();
        $queue = new MailQueueDTO(Ids::new('mq'), $tenant->id, $tenant->name . ' notifications', $email, true, $now, $now, true, true, false);
        $this->queues->save($queue);
        return $queue;
    }

    /**
     * @param array<string, mixed> $context
     * @return array{subject:string, headline:string, intro:string, comment:?string}
     */
    private function compose(TicketDTO $ticket, TenantDTO $tenant, string $kind, array $context): array
    {
        $title = $this->shorten($ticket->title, 90);

        if ($kind === 'agent_created') {
            return [
                'subject' => sprintf('[%s] New incident: %s', $ticket->number, $title),
                'headline' => 'New incident in your support queue',
                'intro' => sprintf(
                    'A new incident has been logged for %s and routed to your team. Open Tiny Tickets to review and pick it up.',
                    $tenant->name
                ),
                'comment' => null,
            ];
        }
        if (str_starts_with($kind, 'agent_')) {
            $event = (string) ($context['eventText'] ?? 'The incident was updated.');
            return [
                'subject' => sprintf('[%s] Update: %s', $ticket->number, $this->shorten($event, 70)),
                'headline' => 'Incident updated',
                'intro' => $event . ' Open Tiny Tickets for the full timeline.',
                'comment' => null,
            ];
        }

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

        if ($kind === 'feedback_request') {
            return [
                'subject' => sprintf('[%s] How did we do?', $ticket->number),
                'headline' => 'Tell us how we did',
                'intro' => sprintf(
                    'Your incident has been resolved. Please take a moment to rate the support you received from %s - it helps us improve.',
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

        if ($kind === 'major_incident_update') {
            $updateTitle = $this->shorten((string) ($context['updateTitle'] ?? 'Major incident update'), 70);
            return [
                'subject' => sprintf('[%s] Major incident update: %s', $ticket->number, $updateTitle),
                'headline' => 'Major incident update',
                'intro' => sprintf('%s has posted a major incident update for %s. Current status: %s.', $tenant->name, $ticket->number, $this->config->statusLabel($ticket->status)),
                'comment' => (string) ($context['updateBody'] ?? ''),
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
        return rtrim(mb_substr($value, 0, $max - 1)) . '...';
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
