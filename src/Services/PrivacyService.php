<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * GDPR helper: creates and verifies opaque unsubscribe tokens and updates the
 * requester's email preference. Tokens contain no personal data; they encode
 * the tenant and ticket ids and are authenticated with the app secret.
 */
final class PrivacyService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TicketRepositoryInterface $tickets,
    ) {
    }

    public function unsubscribeToken(string $tenantId, string $ticketId): string
    {
        $payload = self::base64UrlEncode($tenantId . '|' . $ticketId);
        $signature = hash_hmac('sha256', $payload, $this->users->appSecret());
        return $payload . '.' . $signature;
    }

    /**
     * Withdraw email updates for one incident. Safe to call repeatedly.
     *
     * @return array{ticketNumber:string, notifyRequester:bool, alreadyUnsubscribed:bool}
     */
    public function unsubscribe(string $token): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw HttpException::notFound('This unsubscribe link is invalid or has expired.', 'invalid_unsubscribe_token');
        }
        [$payload, $signature] = $parts;
        $expected = hash_hmac('sha256', $payload, $this->users->appSecret());
        if (!hash_equals($expected, $signature)) {
            throw HttpException::notFound('This unsubscribe link is invalid or has expired.', 'invalid_unsubscribe_token');
        }

        $decoded = self::base64UrlDecode($payload);
        $segments = explode('|', $decoded);
        if (count($segments) !== 2 || $segments[0] === '' || $segments[1] === '') {
            throw HttpException::notFound('This unsubscribe link is invalid or has expired.', 'invalid_unsubscribe_token');
        }
        [$tenantId, $ticketId] = $segments;

        $ticket = $this->tickets->find($tenantId, $ticketId);
        if ($ticket === null) {
            throw HttpException::notFound('This unsubscribe link is invalid or has expired.', 'invalid_unsubscribe_token');
        }

        if (!$ticket->requester->notifyRequester) {
            return [
                'ticketNumber' => $ticket->number,
                'notifyRequester' => false,
                'alreadyUnsubscribed' => true,
            ];
        }

        $now = Dates::now();
        $ticket->requester->notifyRequester = false;
        $ticket->requester->emailPreferenceUpdatedAt = $now;
        $ticket->requester->emailPreferenceSource = 'unsubscribe';
        $ticket->events[] = new TimelineEventDTO(
            id: Ids::new('evt'),
            type: 'email_unsubscribed',
            at: $now,
            actorId: null,
            actorName: 'Requester',
            visibility: TimelineEventDTO::VISIBILITY_PUBLIC,
            message: 'Email updates were turned off for this incident.',
            meta: [],
        );
        $ticket->version++;
        $ticket->updatedAt = $now;
        $this->tickets->save($ticket);

        return [
            'ticketNumber' => $ticket->number,
            'notifyRequester' => false,
            'alreadyUnsubscribed' => false,
        ];
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        $padded = str_pad($value, (int) (ceil(strlen($value) / 4) * 4), '=', STR_PAD_RIGHT);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
