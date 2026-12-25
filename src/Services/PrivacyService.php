<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TinyTicketsContractInterface;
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
    public const RESTRICTIONS_FILE = 'privacy_restrictions.json';
    private const RESTRICTIONS_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly ?TinyTicketsContractInterface $tickets = null,
        private readonly ?StorageInterface $store = null,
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

        $ticket = $this->tickets?->findTicket($tenantId, $ticketId);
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
        $this->tickets?->saveTicket($ticket);

        return [
            'ticketNumber' => $ticket->number,
            'notifyRequester' => false,
            'alreadyUnsubscribed' => false,
        ];
    }


    /** Restrict outbound processing/email for a requester email in one tenant. */
    public function restrictEmail(string $tenantId, string $email, string $source = 'privacy_request', string $note = ''): void
    {
        $email = strtolower(trim($email));
        if ($this->store === null || $email === '') {
            return;
        }
        $now = Dates::now();
        $this->store->mutateTenant($tenantId, self::RESTRICTIONS_FILE, static function (array &$doc) use ($tenantId, $email, $source, $note, $now): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId && strtolower((string) ($item['email'] ?? '')) === $email) {
                    $doc['items'][$index]['updatedAt'] = $now;
                    $doc['items'][$index]['source'] = $source;
                    if ($note !== '') {
                        $doc['items'][$index]['note'] = $note;
                    }
                    return;
                }
            }
            $doc['items'][] = [
                'id' => Ids::new('prst'),
                'tenantId' => $tenantId,
                'email' => $email,
                'source' => $source,
                'note' => $note,
                'restrictedAt' => $now,
                'updatedAt' => $now,
            ];
        }, self::RESTRICTIONS_DOC);
    }

    public function unrestrictEmail(string $tenantId, string $email): void
    {
        $email = strtolower(trim($email));
        if ($this->store === null || $email === '') {
            return;
        }
        $this->store->mutateTenant($tenantId, self::RESTRICTIONS_FILE, static function (array &$doc) use ($tenantId, $email): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter($items, static fn (mixed $item): bool => !(is_array($item) && ($item['tenantId'] ?? null) === $tenantId && strtolower((string) ($item['email'] ?? '')) === $email)));
        }, self::RESTRICTIONS_DOC);
    }

    public function isRestrictedEmail(string $tenantId, string $email): bool
    {
        $email = strtolower(trim($email));
        if ($this->store === null || $email === '') {
            return false;
        }
        $doc = $this->store->readTenant($tenantId, self::RESTRICTIONS_FILE, self::RESTRICTIONS_DOC);
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId && strtolower((string) ($item['email'] ?? '')) === $email) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int, array<string, mixed>> */
    public function restrictedEmails(string $tenantId): array
    {
        if ($this->store === null) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::RESTRICTIONS_FILE, self::RESTRICTIONS_DOC);
        return array_values(array_filter(is_array($doc['items'] ?? null) ? $doc['items'] : [], static fn (mixed $item): bool => is_array($item) && ($item['tenantId'] ?? null) === $tenantId));
    }

    /** @return array<int, array<string, mixed>> */
    public function exportRestrictionsForTenant(string $tenantId): array
    {
        return $this->restrictedEmails($tenantId);
    }

    /** @param array<int, array<string, mixed>> $rows */
    public function importRestrictionsForTenant(array $rows, string $tenantId, bool $dry = false): int
    {
        if ($this->store === null) {
            return 0;
        }
        $count = 0;
        foreach ($rows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $email = strtolower(trim((string) ($raw['email'] ?? '')));
            if ($email === '') {
                continue;
            }
            $count++;
            if ($dry) {
                continue;
            }
            $now = Dates::now();
            $this->store->mutateTenant($tenantId, self::RESTRICTIONS_FILE, static function (array &$doc) use ($tenantId, $email, $raw, $now): void {
                $doc['version'] = 1;
                $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                foreach ($doc['items'] as $index => $item) {
                    if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId && strtolower((string) ($item['email'] ?? '')) === $email) {
                        return;
                    }
                }
                $doc['items'][] = [
                    'id' => Ids::new('prst'),
                    'tenantId' => $tenantId,
                    'email' => $email,
                    'source' => (string) ($raw['source'] ?? 'privacy_request'),
                    'note' => (string) ($raw['note'] ?? ''),
                    'restrictedAt' => (string) ($raw['restrictedAt'] ?? $now),
                    'updatedAt' => $now,
                ];
            }, self::RESTRICTIONS_DOC);
        }
        return $count;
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
