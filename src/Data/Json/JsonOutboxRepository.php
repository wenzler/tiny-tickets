<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\OutboxRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Support\Dates;

final class JsonOutboxRepository implements OutboxRepositoryInterface
{
    private const FILE = 'outbox.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    private const SORTABLE = ['createdAt', 'updatedAt', 'status', 'ticketNumber', 'subject'];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function search(
        string $tenantId,
        ?string $search,
        string $sort,
        string $order,
        int $offset,
        int $limit,
    ): array {
        $needle = $search !== null ? mb_strtolower(trim($search)) : '';
        $items = [];
        foreach ($this->rawItems($tenantId) as $raw) {
            if (!is_array($raw) || ($raw['tenantId'] ?? null) !== $tenantId) {
                continue;
            }
            if ($needle !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($raw['ticketNumber'] ?? ''),
                    (string) ($raw['toEmail'] ?? ''),
                    (string) ($raw['subject'] ?? ''),
                    (string) ($raw['status'] ?? ''),
                    (string) ($raw['kind'] ?? ''),
                ]));
                if (!str_contains($haystack, $needle)) {
                    continue;
                }
            }
            $items[] = OutboxMessageDTO::fromArray($raw);
        }

        $sort = in_array($sort, self::SORTABLE, true) ? $sort : 'createdAt';
        $direction = strtolower($order) === 'asc' ? 1 : -1;
        usort($items, static function (OutboxMessageDTO $a, OutboxMessageDTO $b) use ($sort, $direction): int {
            $result = match ($sort) {
                'updatedAt' => strcmp($a->updatedAt, $b->updatedAt),
                'status' => strcmp($a->status, $b->status),
                'ticketNumber' => strnatcasecmp($a->ticketNumber, $b->ticketNumber),
                'subject' => strnatcasecmp($a->subject, $b->subject),
                default => strcmp($a->createdAt, $b->createdAt),
            };
            if ($result !== 0) {
                return $result * $direction;
            }
            return strcmp($b->id, $a->id);
        });

        $total = count($items);
        $page = array_slice($items, max(0, $offset), max(0, $limit));

        return ['items' => $page, 'total' => $total];
    }

    public function find(string $tenantId, string $id): ?OutboxMessageDTO
    {
        foreach ($this->rawItems($tenantId) as $raw) {
            if (is_array($raw) && ($raw['id'] ?? null) === $id && ($raw['tenantId'] ?? null) === $tenantId) {
                return OutboxMessageDTO::fromArray($raw);
            }
        }
        return null;
    }

    public function findByMessageId(string $tenantId, string $messageId): ?OutboxMessageDTO
    {
        $messageId = trim($messageId);
        if ($messageId === '') {
            return null;
        }
        foreach ($this->rawItems($tenantId) as $raw) {
            if (!is_array($raw) || ($raw['tenantId'] ?? null) !== $tenantId) {
                continue;
            }
            if (isset($raw['messageId']) && $raw['messageId'] !== '' && hash_equals((string) $raw['messageId'], $messageId)) {
                return OutboxMessageDTO::fromArray($raw);
            }
        }
        return null;
    }

    public function save(OutboxMessageDTO $message): void
    {
        $this->store->mutateTenant($message->tenantId, self::FILE, static function (array &$doc) use ($message): void {
            $doc['items'] = $doc['items'] ?? [];
            $found = false;
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $message->id) {
                    $doc['items'][$index] = $message->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['items'][] = $message->toArray();
            }
        }, self::DEFAULT_DOC);
    }

    public function lease(string $tenantId, array $queueIds, int $limit, int $leaseSeconds): array
    {
        $queueIds = array_values(array_unique(array_filter(array_map('strval', $queueIds), static fn (string $id): bool => $id !== '')));
        if ($queueIds === [] || $limit < 1) {
            return [];
        }
        $now = Dates::now();
        $leased = [];
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $queueIds, $limit, $leaseSeconds, $now, &$leased): void {
            $doc['items'] = $doc['items'] ?? [];
            $candidates = [];
            foreach ($doc['items'] as $index => $item) {
                if (!is_array($item) || ($item['tenantId'] ?? null) !== $tenantId) {
                    continue;
                }
                $queueId = (string) ($item['queueId'] ?? '');
                // Legacy queued rows from before mail queues existed have no
                // queueId; treat them as belonging to the first requested queue.
                if ($queueId !== '' && !in_array($queueId, $queueIds, true)) {
                    continue;
                }
                $status = (string) ($item['status'] ?? OutboxMessageDTO::STATUS_QUEUED);
                $expiredLease = $status === OutboxMessageDTO::STATUS_LEASED
                    && isset($item['leaseExpiresAt'])
                    && Dates::isPast((string) $item['leaseExpiresAt'], $now);
                if ($status !== OutboxMessageDTO::STATUS_QUEUED && !$expiredLease) {
                    continue;
                }
                $candidates[] = ['index' => $index, 'createdAt' => (string) ($item['createdAt'] ?? ''), 'id' => (string) ($item['id'] ?? '')];
            }
            usort($candidates, static fn (array $a, array $b): int => [$a['createdAt'], $a['id']] <=> [$b['createdAt'], $b['id']]);
            foreach (array_slice($candidates, 0, $limit) as $candidate) {
                $index = $candidate['index'];
                $token = bin2hex(random_bytes(16));
                if ((string) ($doc['items'][$index]['queueId'] ?? '') === '') {
                    $doc['items'][$index]['queueId'] = $queueIds[0];
                }
                $doc['items'][$index]['status'] = OutboxMessageDTO::STATUS_LEASED;
                $doc['items'][$index]['leaseToken'] = $token;
                $doc['items'][$index]['leaseExpiresAt'] = Dates::addMinutes($now, max(1, (int) ceil($leaseSeconds / 60)));
                $doc['items'][$index]['attempts'] = (int) ($doc['items'][$index]['attempts'] ?? 0) + 1;
                $doc['items'][$index]['updatedAt'] = $now;
                $leased[] = OutboxMessageDTO::fromArray($doc['items'][$index]);
            }
        }, self::DEFAULT_DOC);
        return $leased;
    }

    /** @return array<int, mixed> */
    private function rawItems(string $tenantId): array
    {
        $items = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? [];
        return is_array($items) ? $items : [];
    }
}
