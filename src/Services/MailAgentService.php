<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\OutboxRepositoryInterface;
use TinyTickets\Contracts\TinyTicketsContractInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CommentDTO;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Html;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Message-gateway API used by mail agents. Agents authenticate with a Bearer
 * API token for a tenant-bound user holding the core:message_gateway role. Core
 * leases outbox messages transactionally so multiple agents can serve
 * different accounts safely; each account is still recommended to have one
 * active agent to avoid lease races.
 */
final class MailAgentService
{
    public function __construct(
        private readonly OutboxRepositoryInterface $outbox,
        private readonly MailQueueRepositoryInterface $queues,
        private readonly ?TinyTicketsContractInterface $tickets = null,
        private readonly NotificationService $notifications,
        private readonly StorageInterface $store,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return array<int, array<string, mixed>> */
    public function queues(AuthContextDTO $ctx): array
    {
        $this->requireAgent($ctx);
        $rows = [];
        foreach ($this->queues->forTenant($ctx->tenant->id) as $queue) {
            $rows[] = [
                'id' => $queue->id,
                'name' => $queue->name,
                'email' => $queue->email,
                'enabled' => $queue->enabled,
            ];
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    public function lease(AuthContextDTO $ctx, array $input): array
    {
        $this->requireAgent($ctx);
        $accountEmails = array_values(array_unique(array_map(
            static fn (string $e): string => strtolower(trim($e)),
            Input::stringList($input['accountEmails'] ?? $input['emails'] ?? [])
        )));
        if ($accountEmails === []) {
            throw HttpException::validation(['accountEmails' => 'Provide at least one configured account email address.']);
        }
        $limit = Input::int($input['limit'] ?? 10, 10) ?? 10;
        $limit = max(1, min(100, $limit));
        $leaseSeconds = Input::int($input['leaseSeconds'] ?? 300, 300) ?? 300;
        $leaseSeconds = max(30, min(3600, $leaseSeconds));

        $queuesByEmail = [];
        foreach ($this->queues->forTenant($ctx->tenant->id) as $queue) {
            if ($queue->enabled && in_array(strtolower($queue->email), $accountEmails, true)) {
                $queuesByEmail[strtolower($queue->email)] = $queue;
            }
        }
        if ($queuesByEmail === []) {
            return ['messages' => [], 'queues' => []];
        }

        $queuesById = [];
        foreach ($queuesByEmail as $queue) {
            $queuesById[$queue->id] = $queue;
        }
        $leased = $this->outbox->lease($ctx->tenant->id, array_map(static fn ($q): string => $q->id, $queuesByEmail), $limit, $leaseSeconds);
        $messages = [];
        foreach ($leased as $message) {
            $queueEmail = strtolower((string) ($message->queueEmail ?? ''));
            $queue = $queuesByEmail[$queueEmail] ?? ($message->queueId !== null ? ($queuesById[$message->queueId] ?? null) : null);
            if ($queue === null) {
                continue;
            }
            if ($message->queueEmail !== $queue->email || $message->messageId === '') {
                $domain = substr(strrchr($queue->email, '@') ?: '@tiny-tickets.local', 1);
                $message->queueEmail = $queue->email;
                if ($message->messageId === '') {
                    $message->messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
                }
                $this->outbox->save($message);
            }
            $messages[] = $this->leasePayload($message, $ctx, $queue->email);
        }
        return [
            'messages' => $messages,
            'queues' => array_map(static fn ($q): array => ['id' => $q->id, 'name' => $q->name, 'email' => $q->email], array_values($queuesByEmail)),
        ];
    }

    /** @return array<string, mixed> */
    public function ack(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireAgent($ctx);
        $message = $this->leasedMessage($ctx, $id, (string) ($input['leaseToken'] ?? ''));
        $message->status = OutboxMessageDTO::STATUS_SENT;
        $message->transport = $this->cleanTransport($input['transport'] ?? 'smtp');
        $message->error = null;
        $message->sentAt = Dates::now();
        $message->updatedAt = $message->sentAt;
        $message->leaseToken = null;
        $message->leaseExpiresAt = null;
        $this->outbox->save($message);
        $this->appendTicketEvent($message, 'notification_sent', sprintf(
            'Update email sent to %s via %s.',
            Html::maskEmail($message->toEmail),
            $message->transport
        ));
        return $this->messageAdmin($message);
    }

    /** @return array<string, mixed> */
    public function fail(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireAgent($ctx);
        $message = $this->leasedMessage($ctx, $id, (string) ($input['leaseToken'] ?? ''));
        $error = trim((string) ($input['error'] ?? 'Delivery failed.'));
        $this->markFailed($message, $this->cleanTransport($input['transport'] ?? 'smtp'), $error, true);
        return $this->messageAdmin($message);
    }

    /** @return array<string, mixed> */
    public function bounce(AuthContextDTO $ctx, array $input): array
    {
        $this->requireAgent($ctx);
        $messageId = trim((string) ($input['messageId'] ?? ''));
        if ($messageId === '') {
            throw HttpException::validation(['messageId' => 'Provide the original Message-ID from the delivery status notification.']);
        }
        $message = $this->outbox->findByMessageId($ctx->tenant->id, $messageId);
        if ($message === null) {
            return ['matched' => false, 'message' => 'No queued message matches this Message-ID.'];
        }
        $diagnostic = trim((string) ($input['diagnostic'] ?? $input['error'] ?? 'Undelivered mail reported by the mail daemon.'));
        $recipient = trim((string) ($input['recipient'] ?? ''));
        $error = 'Undelivered mail' . ($recipient !== '' ? ' for ' . $recipient : '') . ': ' . $diagnostic;
        if ($message->status !== OutboxMessageDTO::STATUS_FAILED) {
            $this->markFailed($message, $message->transport ?? 'smtp', $error, false);
        }
        return ['matched' => true, 'message' => $this->messageAdmin($message)];
    }

    /** @return array<string, mixed> */
    public function heartbeat(AuthContextDTO $ctx, array $input): array
    {
        $this->requireAgent($ctx);
        $name = trim((string) ($input['agentName'] ?? $input['name'] ?? 'mail-agent'));
        if ($name === '') {
            $name = 'mail-agent';
        }
        $accountEmails = array_values(array_unique(array_map(
            static fn (string $e): string => strtolower(trim($e)),
            Input::stringList($input['accounts'] ?? $input['accountEmails'] ?? [])
        )));
        $now = Dates::now();
        $record = [
            'id' => $ctx->tokenId ?? ('agent_' . substr(hash('sha256', $name), 0, 12)),
            'tenantId' => $ctx->tenant->id,
            'agentName' => mb_substr($name, 0, 120),
            'version' => mb_substr((string) ($input['version'] ?? ''), 0, 40),
            'accounts' => $accountEmails,
            'lastError' => isset($input['lastError']) && is_string($input['lastError']) ? mb_substr($input['lastError'], 0, 300) : null,
            'lastSeenAt' => $now,
        ];
        $this->store->mutateTenant($ctx->tenant->id, 'mail_agents.json', static function (array &$doc) use ($record): void {
            $doc['version'] = 1;
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $record['id']) {
                    $doc['items'][$index] = $record;
                    return;
                }
            }
            $doc['items'][] = $record;
        }, ['version' => 1, 'items' => []]);
        return $record;
    }

    /** @return array<int, array<string, mixed>> */
    public function agents(AuthContextDTO $ctx): array
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_mail_agent', 'view')
            : ($ctx->isMasterAdmin() || $ctx->can('core:admin.mail') || $ctx->can('core:admin.notifications'));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to view mail agents.');
        }
        $doc = $this->store->readTenant($ctx->tenant->id, 'mail_agents.json', ['version' => 1, 'items' => []]);
        $out = [];
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['lastSeenAt'] ?? ''), (string) ($a['lastSeenAt'] ?? '')));
        return $out;
    }

    /**
     * Skeleton (not recommended) inbound handler. It never creates tickets: it
     * only appends a public reply when In-Reply-To/References points at a
     * notification for an incident and the sender matches the requester email.
     *
     * @return array<string, mixed>
     */
    public function inbound(AuthContextDTO $ctx, array $input): array
    {
        $this->requireAgent($ctx);
        $accountEmail = strtolower(trim((string) ($input['accountEmail'] ?? '')));
        $from = strtolower(trim((string) ($input['from'] ?? '')));
        if ($accountEmail === '' || !Input::isEmail($accountEmail)) {
            throw HttpException::validation(['accountEmail' => 'Provide the receiving queue account email.']);
        }
        if (!Input::isEmail($from)) {
            return ['status' => 'ignored', 'reason' => 'invalid_sender'];
        }
        $queue = $this->queues->findByEmail($ctx->tenant->id, $accountEmail);
        if ($queue === null || !$queue->enabled) {
            return ['status' => 'ignored', 'reason' => 'account_not_configured'];
        }

        $refs = [];
        foreach (['inReplyTo', 'references'] as $key) {
            $raw = $input[$key] ?? '';
            if (is_array($raw)) {
                foreach ($raw as $value) {
                    if (is_string($value)) {
                        $refs[] = $value;
                    }
                }
            } elseif (is_string($raw)) {
                $refs[] = $raw;
            }
        }
        $messageIds = [];
        foreach ($refs as $ref) {
            if (preg_match_all('/<[^<>\s]+>/', $ref, $matches) > 0) {
                foreach ($matches[0] as $token) {
                    $messageIds[] = $token;
                }
            } elseif (trim($ref) !== '') {
                $messageIds[] = trim($ref);
            }
        }
        $messageIds = array_values(array_unique($messageIds));
        $outboxMessage = null;
        foreach ($messageIds as $messageId) {
            $outboxMessage = $this->outbox->findByMessageId($ctx->tenant->id, $messageId);
            if ($outboxMessage !== null) {
                break;
            }
        }
        if ($outboxMessage === null) {
            return ['status' => 'ignored', 'reason' => 'no_reference_match'];
        }
        $ticket = $this->tickets?->findTicket($ctx->tenant->id, $outboxMessage->ticketId);
        if ($ticket === null) {
            return ['status' => 'ignored', 'reason' => 'ticket_missing'];
        }
        if (strtolower($ticket->requester->email) !== $from) {
            return ['status' => 'ignored', 'reason' => 'sender_mismatch'];
        }
        if ($ticket->status === 'cancelled') {
            return ['status' => 'ignored', 'reason' => 'ticket_cancelled'];
        }
        $body = trim((string) ($input['body'] ?? $input['text'] ?? ''));
        if ($body === '') {
            return ['status' => 'ignored', 'reason' => 'empty_body'];
        }
        $body = mb_substr($body, 0, 5000);
        $now = Dates::now();
        $comment = new CommentDTO(
            id: Ids::new('cmt'),
            authorId: 'email',
            authorName: $ticket->requester->name,
            authorRole: 'app:tiny_tickets:service_requester',
            body: $body,
            visibility: CommentDTO::VISIBILITY_PUBLIC,
            createdAt: $now,
            viaEmail: false,
        );
        $ticket->comments[] = $comment;
        $ticket->events[] = new TimelineEventDTO(
            id: Ids::new('evt'),
            type: 'comment_added',
            at: $now,
            actorId: null,
            actorName: $ticket->requester->name,
            visibility: TimelineEventDTO::VISIBILITY_PUBLIC,
            message: 'Public reply added by inbound email.',
            meta: ['commentId' => $comment->id, 'visibility' => 'public', 'source' => 'inbound_email'],
        );
        $ticket->version++;
        $ticket->updatedAt = $now;
        $this->tickets?->saveTicket($ticket);
        return ['status' => 'accepted', 'ticketId' => $ticket->id, 'ticketNumber' => $ticket->number, 'commentId' => $comment->id];
    }

    /** @return array<string, mixed> */
    private function leasePayload(OutboxMessageDTO $message, AuthContextDTO $ctx, string $queueEmail): array
    {
        return [
            'id' => $message->id,
            'queueId' => $message->queueId,
            'queueEmail' => $queueEmail,
            'fromEmail' => $queueEmail,
            'fromName' => $ctx->tenant->name,
            'messageId' => $message->messageId,
            'toEmail' => $message->toEmail,
            'toName' => $message->toName,
            'replyTo' => null,
            'subject' => $message->subject,
            'textBody' => $message->textBody,
            'htmlBody' => $message->htmlBody,
            'leaseToken' => $message->leaseToken,
            'leaseExpiresAt' => $message->leaseExpiresAt,
            'attempts' => $message->attempts,
            'kind' => $message->kind,
            'ticketId' => $message->ticketId,
            'ticketNumber' => $message->ticketNumber,
        ];
    }

    private function leasedMessage(AuthContextDTO $ctx, string $id, string $leaseToken): OutboxMessageDTO
    {
        $message = $this->outbox->find($ctx->tenant->id, $id);
        if ($message === null) {
            throw HttpException::notFound('Queued message not found.', 'message_not_found');
        }
        if ($message->status !== OutboxMessageDTO::STATUS_LEASED || $message->leaseToken === null || $leaseToken === '' || !hash_equals($message->leaseToken, $leaseToken)) {
            throw HttpException::conflict('The message lease is missing, expired or belongs to another agent.', 'lease_mismatch');
        }
        return $message;
    }

    private function markFailed(OutboxMessageDTO $message, string $transport, string $error, bool $clearLease): void
    {
        $message->status = OutboxMessageDTO::STATUS_FAILED;
        $message->transport = $transport;
        $message->error = mb_substr($error !== '' ? $error : 'Delivery failed.', 0, 300);
        $message->updatedAt = Dates::now();
        if ($clearLease) {
            $message->leaseToken = null;
            $message->leaseExpiresAt = null;
        }
        $this->outbox->save($message);
        $this->appendTicketEvent($message, 'notification_failed', sprintf(
            'Update email to %s failed via %s: %s',
            Html::maskEmail($message->toEmail),
            $message->transport ?? 'mail',
            $message->error
        ));
    }

    private function appendTicketEvent(OutboxMessageDTO $message, string $type, string $text): void
    {
        $ticket = $this->tickets?->findTicket($message->tenantId, $message->ticketId);
        if ($ticket === null) {
            return;
        }
        $ticket->events[] = new TimelineEventDTO(
            id: Ids::new('evt'),
            type: $type,
            at: Dates::now(),
            actorId: null,
            actorName: 'System',
            visibility: TimelineEventDTO::VISIBILITY_INTERNAL,
            message: $text,
            meta: [
                'outboxId' => $message->id,
                'notificationStatus' => $message->status,
                'kind' => $message->kind,
                'transport' => $message->transport,
            ],
        );
        $ticket->updatedAt = Dates::now();
        $this->tickets?->saveTicket($ticket);
    }

    private function cleanTransport(mixed $value): string
    {
        $transport = strtolower(trim((string) $value));
        return preg_match('/^[a-z0-9_.-]{1,32}$/', $transport) === 1 ? $transport : 'smtp';
    }

    private function requireAgent(AuthContextDTO $ctx): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_mail_agent', 'operate')
            : $ctx->can('core:mail.agent');
        if (!$allowed) {
            throw HttpException::forbidden('This endpoint requires a message gateway API token.');
        }
    }

    /** @return array<string, mixed> */
    private function messageAdmin(OutboxMessageDTO $message): array
    {
        return [
            'id' => $message->id,
            'status' => $message->status,
            'transport' => $message->transport,
            'error' => $message->error,
            'attempts' => $message->attempts,
            'sentAt' => $message->sentAt,
            'recipient' => Html::maskEmail($message->toEmail),
        ];
    }
}
